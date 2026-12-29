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

namespace Export\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\ParameterType;

class V2Dot0Dot4 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-29 12:00:00');
    }

    public function up(): void
    {
        $conn = $this->getDbal();
        $schemaManager = $conn->createSchemaManager();

        if (!$schemaManager->tablesExist(['export_feed', 'export_configurator_item'])) {
            return;
        }

        $feeds = $conn->createQueryBuilder()
            ->select('id', 'entity')
            ->from('export_feed')
            ->where('deleted = :false')
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchAllAssociative();

        $singleParent = [];
        foreach ($feeds as $feed) {
            $entityName = (string)$feed['entity'];
            if (!isset($singleParent[$entityName])) {
                $tableName = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $entityName));
                $singleParent[$entityName] = $schemaManager->tablesExist([$tableName])
                    && !$schemaManager->tablesExist(["{$tableName}_hierarchy"])
                    && isset($schemaManager->listTableColumns($tableName)['parent_id']);
            }

            if ($singleParent[$entityName]) {
                $this->migrateItems($feed['id']);
            }
        }
    }

    private function migrateItems(string $feedId): void
    {
        $conn = $this->getDbal();

        $names = $conn->createQueryBuilder()
            ->select('name')
            ->from('export_configurator_item')
            ->where('export_feed_id = :feedId')
            ->andWhere('deleted = :false')
            ->setParameter('feedId', $feedId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->fetchFirstColumn();

        if (!in_array('parents', $names, true) || in_array('parent', $names, true)) {
            return;
        }

        $conn->createQueryBuilder()
            ->update('export_configurator_item')
            ->set('name', ':parent')
            ->set('export_into_separate_columns', ':false')
            ->set('offset_relation', ':offset')
            ->set('limit_relation', ':limit')
            ->set('sort_field_relation', ':null')
            ->set('sort_order_relation', ':sortOrder')
            ->where('export_feed_id = :feedId')
            ->andWhere('name = :parents')
            ->andWhere('deleted = :false')
            ->setParameter('parent', 'parent')
            ->setParameter('parents', 'parents')
            ->setParameter('offset', 0, ParameterType::INTEGER)
            ->setParameter('limit', 20, ParameterType::INTEGER)
            ->setParameter('null', null, ParameterType::NULL)
            ->setParameter('sortOrder', 'ASC')
            ->setParameter('feedId', $feedId)
            ->setParameter('false', false, ParameterType::BOOLEAN)
            ->executeStatement();
    }
}
