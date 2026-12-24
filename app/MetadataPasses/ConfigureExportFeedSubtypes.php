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

namespace Export\MetadataPasses;

use Atro\Core\Metadata\CompilationContext;
use Atro\Core\Metadata\Interfaces\MetadataPassInterface;

final class ConfigureExportFeedSubtypes implements MetadataPassInterface
{
    public static function getLoadOrder(): int
    {
        return 139;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        foreach ($metadata['app']['exportTypes'] ?? [] as $type => $typeData) {
            if (!empty($typeData['fileTypeRequired'])) {
                $metadata['entityDefs']['ExportFeed']['fields']['fileType']['conditionalProperties']['required']['conditionGroup'][0]['type'] = 'in';
                $metadata['entityDefs']['ExportFeed']['fields']['fileType']['conditionalProperties']['required']['conditionGroup'][0]['attribute'] = 'type';
                $metadata['entityDefs']['ExportFeed']['fields']['fileType']['conditionalProperties']['required']['conditionGroup'][0]['value'][] = $type;
            }
        }

        $this->prepareSubtypeClientDefs($metadata);
    }

    private function prepareSubtypeClientDefs(array &$data): void
    {
        $clientDefs = $data['clientDefs']['ExportFeed'] ?? [];

        foreach ($data['scopes'] ?? [] as $scope => $scopeDefs) {
            if (($scopeDefs['type'] ?? null) !== 'Subtype' || ($scopeDefs['supertypeId'] ?? null) !== 'ExportFeed') {
                continue;
            }

            foreach (['iconClass', 'confirm', 'bottomPanels'] as $key) {
                if (isset($clientDefs[$key])) {
                    $data['clientDefs'][$scope][$key] ??= $clientDefs[$key];
                }
            }

            $data['clientDefs'][$scope]['views']['detail'] ??= $clientDefs['views']['detail'];
            $data['clientDefs'][$scope]['recordViews']['detail'] ??= $clientDefs['recordViews']['detail'];
        }
    }
}
