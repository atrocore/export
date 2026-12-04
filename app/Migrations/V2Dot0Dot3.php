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
use Doctrine\DBAL\Schema\Schema;

class V2Dot0Dot3 extends Base
{
    /**
     * The value of the type of the HTTP request export feeds before they became the subtype ExportFeedTypeHttp.
     */
    protected const OLD_TYPE = 'httpPro';

    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-04 12:00:00');
    }

    public function up(): void
    {
        $this->createEntityTables();
        $this->migrateExportFeed();
    }

    /**
     * The tables of the headers and of the response validators of the HTTP request export feeds. They exist when the
     * module Export HTTP was installed.
     */
    protected function createEntityTables(): void
    {
        $fromSchema = $this->getCurrentSchema();
        $toSchema = clone $fromSchema;

        $this->createEntityTable($toSchema, 'export_http_header', [
            'value'          => ['text'],
            'export_feed_id' => ['string', ['length' => 36]],
        ], ['export_feed_id']);

        $this->createEntityTable($toSchema, 'export_http_validator', [
            'validator' => ['text'],
        ]);

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }

        if ($this->isPgSQL()) {
            foreach (['export_http_header', 'export_http_validator'] as $tableName) {
                $this->getDbal()->executeStatement(sprintf(
                    'CREATE INDEX IF NOT EXISTS %s ON %s USING GIN ("name" gin_trgm_ops)',
                    $this->generateIndexName($tableName . '_name_gin'),
                    $tableName
                ));
            }
        }
    }

    /**
     * A table of an entity of the type Base: the system fields, the given fields and an index on the name, on the
     * system links and on the given links.
     */
    protected function createEntityTable(Schema $schema, string $tableName, array $columns, array $linkColumns = []): void
    {
        if ($schema->hasTable($tableName)) {
            return;
        }

        $table = $schema->createTable($tableName);
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        $table->addColumn('name', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('deleted', 'boolean', ['notnull' => false, 'default' => false]);
        foreach ($columns as $column => $definition) {
            $table->addColumn($column, $definition[0], array_merge(['notnull' => false], $definition[1] ?? []));
        }
        $table->addColumn('created_at', 'datetime', ['notnull' => false]);
        $table->addColumn('modified_at', 'datetime', ['notnull' => false]);
        $table->addColumn('created_by_id', 'string', ['length' => 36, 'notnull' => false]);
        $table->addColumn('modified_by_id', 'string', ['length' => 36, 'notnull' => false]);
        $table->setPrimaryKey(['id']);

        foreach (array_merge(['created_by_id', 'modified_by_id'], $linkColumns, ['name']) as $column) {
            $table->addIndex([$column, 'deleted'], $this->generateIndexName($tableName . '_' . $column));
        }
    }

    /**
     * The HTTP request export feeds are a subtype of ExportFeed now, their type is "http" instead of "httpPro": the
     * connection, the settings of the request, the response validator and the processing of the response are moved to
     * the table of the subtype.
     */
    protected function migrateExportFeed(): void
    {
        $columns = [
            'connectionId'             => ['connection_id', 'type' => 'string', 'length' => 36, 'index' => true, 'source' => 'column'],
            'httpMethod'               => ['http_method', 'type' => 'string', 'length' => 255, 'default' => 'POST', 'source' => 'data'],
            'httpUrl'                  => ['http_url', 'type' => 'text', 'source' => 'data'],
            'exportHttpValidatorId'    => ['export_http_validator_id', 'type' => 'string', 'length' => 36, 'index' => true, 'source' => 'column'],
            'processResponseId'        => ['process_response_id', 'type' => 'string', 'length' => 36, 'index' => true, 'source' => 'column'],
            'processResponseFormatter' => ['process_response_formatter', 'type' => 'text', 'source' => 'column'],
        ];

        $fromSchema = $this->getCurrentSchema();
        if (!$fromSchema->hasTable('export_feed')) {
            return;
        }

        $toSchema = clone $fromSchema;
        $this->createSubtypeTable($toSchema, 'export_feed', 'http', $columns);

        foreach ($this->schemasDiffToSql($fromSchema, $toSchema) as $sql) {
            $this->getDbal()->executeStatement($sql);
        }

        $records = $this->getDbal()->createQueryBuilder()
            ->select('*')
            ->from('export_feed')
            ->where('type = :type')
            ->setParameter('type', self::OLD_TYPE)
            ->fetchAllAssociative();

        foreach ($records as $record) {
            $this->insertSubtypeRecord('export_feed', 'http', $record['id'], $columns, $this->getFeedSettings($record, $columns));
        }

        $this->getDbal()->createQueryBuilder()
            ->update('export_feed')
            ->set('type', ':newType')
            ->where('type = :oldType')
            ->setParameter('newType', 'http')
            ->setParameter('oldType', self::OLD_TYPE)
            ->executeStatement();
    }

    /**
     * The settings of an export feed type: a setting was stored in a column of the export feed table or in the
     * "feedFields" of the "data" field.
     */
    protected function getFeedSettings(array $record, array $columns): array
    {
        $data = @json_decode((string)($record['data'] ?? ''), true);
        $feedFields = is_array($data['feedFields'] ?? null) ? $data['feedFields'] : [];

        $settings = [];
        foreach ($columns as $field => $options) {
            $settings[$field] = $options['source'] === 'data' ? ($feedFields[$field] ?? null) : ($record[$options[0]] ?? null);
        }

        return $settings;
    }

    /**
     * The table of a subtype: the id of the supertype record, which links the subtype record to it and removes it
     * together with it, the columns of the subtype fields.
     */
    protected function createSubtypeTable(Schema $schema, string $supertypeTable, string $type, array $columns): void
    {
        $tableName = $this->getSubtypeTableName($supertypeTable, $type);
        if ($schema->hasTable($tableName)) {
            return;
        }

        $table = $schema->createTable($tableName);
        $table->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);

        $indexes = [];
        foreach ($columns as $options) {
            $column = array_shift($options);
            $type = $options['type'];
            if (!empty($options['index'])) {
                $indexes[] = $column;
            }
            unset($options['type'], $options['index'], $options['source']);
            $table->addColumn($column, $type, array_merge(['notnull' => false], $options));
        }

        $table->setPrimaryKey(['id']);

        $table->addForeignKeyConstraint($supertypeTable, ['id'], ['id'], ['onDelete' => 'CASCADE'], $this->generateForeignKeyName($tableName . '_id'));

        foreach ($indexes as $column) {
            $table->addIndex([$column], $this->generateIndexName($tableName . '_' . $column));
        }
    }

    protected function insertSubtypeRecord(string $supertypeTable, string $type, string $supertypeId, array $columns, array $data): void
    {
        $tableName = $this->getSubtypeTableName($supertypeTable, $type);
        $conn = $this->getDbal();

        $exists = $conn->createQueryBuilder()
            ->select('id')
            ->from($tableName)
            ->where('id = :supertypeId')
            ->setParameter('supertypeId', $supertypeId)
            ->fetchOne();

        if ($exists !== false) {
            return;
        }

        $qb = $conn->createQueryBuilder()
            ->insert($tableName)
            ->setValue('id', ':id')
            ->setParameter('id', $supertypeId);

        foreach ($columns as $field => $options) {
            if (!array_key_exists($field, $data) || $data[$field] === null) {
                continue;
            }

            $qb->setValue($conn->quoteIdentifier($options[0]), ":$field");
            $qb->setParameter($field, (string)$data[$field]);
        }

        $qb->executeStatement();
    }

    protected function getSubtypeTableName(string $supertypeTable, string $type): string
    {
        return $supertypeTable . '_type_' . strtolower(preg_replace('/([A-Z])/', '_$1', $type));
    }

    protected function generateIndexName(string $name): string
    {
        if (strlen($name) > 55) {
            $name = md5($name);
        }

        return 'IDX_' . strtoupper($name);
    }

    protected function generateForeignKeyName(string $name): string
    {
        if (strlen($name) > 55) {
            $name = md5($name);
        }

        return 'FK_' . strtoupper($name);
    }
}
