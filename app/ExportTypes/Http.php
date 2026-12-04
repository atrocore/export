<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Export\ExportTypes;

use Atro\ConnectionType\ConnectionHttp;
use Atro\ConnectionType\HttpConnectionInterface;
use Atro\Entities\File;
use Atro\Core\Exceptions\BadRequest;
use Espo\ORM\EntityCollection;
use Export\Entities\ExportFeed;
use Export\Entities\ExportJob;
use Import\Services\ImportFeed;

class Http extends Simple
{
    public function runExport(ExportJob $exportJob): File
    {
        /** @var ExportFeed $exportFeed */
        $exportFeed = $exportJob->get('exportFeed');

        // the settings of the HTTP request are stored in the subtype record of the export feed
        $httpFeed = $exportFeed->getSubtype();

        if (!empty($exportJob->get('shouldResend')) && !empty($exportJob->get('file')) && !empty($exportJob->get('requestUrl'))) {
            $attachment = $exportJob->get('file');
            $url        = $exportJob->get('requestUrl');
            $exportJob->set('shouldResend', false);
            if ($this->shouldLoadEntities($exportFeed)) {
                $entities = $this->getEntities();
            }
        } else {
            $attachment = parent::runExport($exportJob);
            // save file to export job
            $exportJob->set('fileId', $attachment->get('id'));
            $this->getEntityManager()->saveEntity($exportJob);

            $httpUrl      = (string)$this->data['feed']['httpUrl'];
            $templateData = [];

            if ($this->shouldLoadEntities($exportFeed)) {
                $entities = $this->getEntities();
            }

            if (str_contains($httpUrl, 'entities') && isset($entities)) {
                $templateData['entities'] = $entities;
            }

            // prepare URL
            $url = $this->renderTemplateContents($httpUrl, $templateData);

            $exportJob->set('requestUrl', $url);
        }

        // get file contents
        $contents = $this->getEntityManager()->getRepository('File')->getContents($attachment);

        /**
         * Prepare headers
         */
        $headers = [];
        if (!empty($this->data['feed']['httpHeaders'])) {
            foreach ($this->data['feed']['httpHeaders'] as $v) {
                if (strtolower($v['key']) === 'content-type') {
                    $hasContentType = true;
                }
                $headers[] = "{$v['key']}: {$v['value']}";
            }
        }

        if (empty($hasContentType)) {
            $headers[] = 'Content-Type: ' . $attachment->get('mimeType');
        }

        $response = $this
            ->createConnection($this->data['feed']['connectionId'] ?? null)
            ->request($url, $this->data['feed']['httpMethod'], $headers, $contents, false);

        $httpCode        = $response->getCode();
        $output          = $response->getOutput();
        $responseHeaders = $response->getHeaders();

        $exportHttpValidator = $httpFeed?->get('exportHttpValidator');
        if (!empty($exportHttpValidator)) {
            $res     = $this->renderTemplateContents($exportHttpValidator->get('validator'), ['httpCode' => $httpCode, 'responseText' => $output, 'responseHeaders' => $responseHeaders, 'entities' => $entities ?? []]);
            $res     = trim($res);
            $success = strtolower($res) === 'true' || $res === '1';
            if (empty($success)) {
                throw new BadRequest("Validation failed for validator {$exportHttpValidator->get('name')}. \n Result: $res \n Response Code: $httpCode \n Body: $output");
            }
        } else {
            // Standard validation
            if ($httpCode < 200 || $httpCode >= 300) {
                throw new BadRequest("Url: $url\nResponse Code: $httpCode\nBody: $output");
            }
        }

        if ((!empty($output) || !empty($responseHeaders)) && !empty($importFeed = $httpFeed?->get('processResponse'))) {
            $attachmentData = new \stdClass();

            $nameParts = $attachment->get('name');
            $nameParts = explode('.', $nameParts);
            array_pop($nameParts);

            $attachmentContents = $output;

            $formatter = $httpFeed?->get('processResponseFormatter');
            if (!empty($formatter)) {
                $attachmentContents = $this->renderTemplateContents($formatter, [
                    'httpCode'        => $httpCode,
                    'responseText'    => $output,
                    'responseHeaders' => $responseHeaders,
                    'entities'        => $entities ?? []
                ]);
            }

            $attachmentData->name     = implode('.', $nameParts);
            $attachmentData->folderId = $this->createExportFileFolder($exportFeed)->get('id');
            $attachmentData->hidden   = true;

            switch ($importFeed->get('format')) {
                case 'CSV':
                    $attachmentData->name     .= '.csv';
                    $attachmentData->mimeType = 'text/csv';
                    break;
                case 'Excel':
                    $attachmentData->name     .= '.xlsx';
                    $attachmentData->mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                    break;
                case 'JSON':
                    $attachmentData->name     .= '.json';
                    $attachmentData->mimeType = 'application/json';
                    break;
                case 'XML':
                    $attachmentData->name     .= '.xml';
                    $attachmentData->mimeType = 'application/xml';
                    break;
            }

            try {
                $fileId = $this->getService('File')->createFileViaContents($attachmentData, $attachmentContents);
                if (!empty($fileId)) {
                    /** @var ImportFeed $importFeedService */
                    $importFeedService = $this->getService('ImportFeed');

                    $payload             = new \stdClass();
                    $payload->executeNow = true;
                    $importFeedService->pushJobs($importFeed, $fileId, $payload);
                }
            } catch (\Throwable $e) {
                $GLOBALS['log']->error('Response processing failed: ' . $e->getMessage());
            }
        }

        $exportJob->set('stateMessage', $output);

        return $attachment;
    }


    protected function shouldLoadEntities(ExportFeed $exportFeed): bool
    {
        $httpUrl = (string)$this->data['feed']['httpUrl'];

        if (str_contains($httpUrl, 'entities')) {
            return true;
        }

        $httpFeed = $exportFeed->getSubtype();

        $exportHttpValidator = $httpFeed?->get('exportHttpValidator');
        if (!empty($exportHttpValidator) && str_contains((string)$exportHttpValidator->get('validator'), 'entities')) {
            return true;
        }

        $formatter = (string)$httpFeed?->get('processResponseFormatter');
        if (str_contains($formatter, 'entities') && !empty($httpFeed?->get('processResponse'))) {
            return true;
        }

        return false;
    }

    protected function getEntities(): ?EntityCollection
    {
        if (!empty($this->data['feed']['separateJob'])) {
            return $this->getCollection();
        } else {
            return $this->getFullCollection();
        }
    }

    protected function createConnection(?string $connectionId = null): HttpConnectionInterface
    {
        if (empty($connectionId)) {
            return $this->container->get(ConnectionHttp::class);
        }

        return $this->container->get('connectionFactory')->createById($connectionId);
    }

}
