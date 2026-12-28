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

namespace Export\Repositories;

use Atro\Core\Exceptions\BadRequest;
use Atro\Core\Templates\Repositories\Base;
use Atro\Core\UserContext;
use Atro\Entities\User;
use Espo\ORM\Entity;
use Export\Services\AbstractExportType;

class ExportJob extends Base
{
    private const FINISHED_STATES = ['Success', 'Failed', 'Canceled'];
    private const MAX_JOBS_PER_FEED = 2000;

    protected bool $cacheable = false;

    public function getExportJob(Entity $exportJob): ?Entity
    {
        if (empty($exportJob->get('queueItemId'))) {
            return null;
        }

        return $this->getEntityManager()->getRepository('Job')->get($exportJob->get('queueItemId'));
    }

    protected function init()
    {
        parent::init();

        $this->addDependency('language');
        $this->addDependency('fileManager');
    }

    protected function beforeSave(Entity $entity, array $options = [])
    {
        if (!$entity->isNew() && $entity->isAttributeChanged('state')) {
            if ($entity->get('state') === 'Canceled' && !in_array($entity->getFetched('state'), ['Pending', 'Running'])) {
                throw new BadRequest($this->getInjection('language')->translate('wrongJobState', 'exceptions', 'ExportJob'));
            }
            if ($entity->get('state') === 'Pending') {
                if ($entity->getFetched('state') === 'Running') {
                    throw new BadRequest($this->getInjection('language')->translate('wrongJobState', 'exceptions', 'ExportJob'));
                }
                $qmJob = $this->getExportJob($entity);
                if (empty($qmJob)) {
                    throw new BadRequest($this->getInjection('language')->translate('notExecutableJob', 'exceptions', 'ExportJob'));
                }
                $entity->set('start', (new \DateTime())->format('Y-m-d H:i:s'));
            }
        }

        parent::beforeSave($entity, $options);
    }

    protected function afterSave(Entity $entity, array $options = [])
    {
        parent::afterSave($entity, $options);

        if ($entity->isAttributeChanged('state')) {
            $qmJob = $this->getExportJob($entity);
            if (!empty($qmJob)) {
                if ($entity->get('state') === 'Pending' && in_array($qmJob->get('status'), ['Success', 'Failed', 'Canceled'])) {
                    $this->toPendingQmJob($qmJob);
                }
                if ($entity->get('state') === 'Canceled') {
                    $this->cancelQmJob($qmJob);
                }
            }

            // delete tmp dir
            if (in_array($entity->get('state'), ['Success', 'Failed', 'Canceled'])) {
                $this->getInjection('fileManager')->removeAllInDir(AbstractExportType::TMP_DIR . DIRECTORY_SEPARATOR . $entity->get('id'));
            }

            // update last status
            if (!empty($entity->get('exportFeedId'))) {
                $this->getEntityManager()->getRepository('ExportFeed')
                    ->updateLastStatus($entity->get('exportFeedId'), $entity->get('state'));
            }
        }

        if ($entity->isAttributeChanged('state') && in_array($entity->get('state'), self::FINISHED_STATES)) {
            $this->removeOldJobs((string)$entity->get('exportFeedId'));
        }
    }

    protected function removeOldJobs(string $exportFeedId): void
    {
        if (empty($exportFeedId)) {
            return;
        }

        $newestJobs = $this
            ->select(['id', 'createdAt'])
            ->where([
                'exportFeedId' => $exportFeedId,
                'state'        => self::FINISHED_STATES
            ])
            ->order('createdAt', 'DESC')
            ->limit(self::MAX_JOBS_PER_FEED - 1, 1)
            ->find();

        if (empty($newestJobs[0]) || $this->isCleanupActive($exportFeedId)) {
            return;
        }

        $user = $this->getEntityManager()->getUser();

        $this->switchUser($this->getEntityManager()->getRepository('User')->getGlobalSystemUser());
        try {
            $this->getEntityManager()->getContainer()->get('serviceFactory')->create('ExportJob')->massRemove([
                'where'             => [
                    ['type' => 'equals', 'attribute' => 'exportFeedId', 'value' => $exportFeedId],
                    ['type' => 'in', 'attribute' => 'state', 'value' => self::FINISHED_STATES],
                    ['type' => 'lessThan', 'attribute' => 'createdAt', 'value' => $newestJobs[0]->get('createdAt')]
                ],
                'additionalJobData' => ['cleanupExportFeedId' => $exportFeedId]
            ]);
        } finally {
            $this->switchUser($user);
        }
    }

    protected function switchUser(User $user): void
    {
        $this->getEntityManager()->setUser($user);
        $this->getEntityManager()->getContainer()->get(UserContext::class)->set($user);
    }

    protected function isCleanupActive(string $exportFeedId): bool
    {
        return $this->getEntityManager()->getRepository('Job')
            ->where([
                'payload*' => '%"cleanupExportFeedId":"' . $exportFeedId . '"%',
                'status'   => ['Pending', 'Running', 'Awaiting']
            ])
            ->count() > 0;
    }

    protected function afterRemove(Entity $entity, array $options = [])
    {
        $exportFeed = $this->getEntityManager()->getRepository('ExportFeed')->get($entity->get('exportFeedId'));

        if (empty($exportFeed->get('replaceExistingFile')) && !empty($file = $entity->get('file'))) {
            $this->getEntityManager()->removeEntity($file);
        }

        $qmJob = $this->getExportJob($entity);
        if (!empty($qmJob)) {
            $this->cancelQmJob($qmJob);
            $this->getEntityManager()->removeEntity($qmJob);
        }

        parent::afterRemove($entity, $options);
    }

    protected function toPendingQmJob(Entity $job): void
    {
        $job->set('status', 'Pending');
        $this->getEntityManager()->saveEntity($job);
    }

    protected function cancelQmJob(Entity $job): void
    {
        if (in_array($job->get('status'), ['Pending', 'Running'])) {
            $job->set('status', 'Canceled');
            $this->getEntityManager()->saveEntity($job);

            if (!empty($job->get('payload')->exportJobId)) {
                $queueItems = $this->getEntityManager()->getRepository('Job')
                    ->where([
                        'payload*' => '%"exportJobId":"' . $job->get('payload')->exportJobId . '"%',
                        'status'   => ['Pending', 'Running']
                    ])
                    ->find();
                foreach ($queueItems as $qi) {
                    if (!empty($qi->get('payload')->chunkJob)) {
                        $qi->set('status', 'Canceled');
                        $this->getEntityManager()->saveEntity($qi);
                    }
                }
            }
        }
    }
}
