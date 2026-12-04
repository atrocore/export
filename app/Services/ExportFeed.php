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

namespace Export\Services;

use Atro\Core\AttributeFieldConverter;
use Atro\Core\Container;
use Atro\Core\EventManager\Manager;
use Atro\Core\Exceptions;
use Atro\Core\Templates\Services\Base;
use Atro\Core\Utils\IdGenerator;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Util;
use Espo\ORM\Entity;
use Atro\Core\EventManager\Event;
use Espo\ORM\EntityCollection;
use Espo\ORM\IEntity;
use Export\Jobs\ExportJobCreator;
use Export\TemplateLoaders\AbstractTemplate;
use Export\Entities\ExportFeed as ExportFeedEntity;
use Export\Core\ExportTypes\AbstractExportType;

class ExportFeed extends Base
{
    /**
     * The settings of the file format, the export types read them from the feed data as well.
     */
    public const FORMAT_FIELDS = [
        'entity',
        'csvFieldDelimiter',
        'csvTextQualifier',
        'convertCollectionToString',
        'delimiter',
        'convertRelationsToString',
        'fieldDelimiterForRelation',
        'emptyValue',
        'nullValue',
        'markForNoRelation',
        'markForUnlinkedAttribute',
        'exportByMaxDepth',
    ];

    protected static array $languages = [];

    public function runExport(string $feedId, string $payload = null, ?string $priority = null): bool
    {
        $exportFeed = $this->getEntity($feedId);
        if (empty($exportFeed)) {
            throw new Exceptions\NotFound();
        }

        if (empty($exportFeed->get('isActive'))) {
            return false;
        }

        $decodedPayload    = null;
        $contentLanguageId = null;
        $localeId          = null;
        if (!empty($payload)) {
            $decodedPayload = @json_decode($payload, true);
            if (!empty($decodedPayload)) {
                $contentLanguageId = $decodedPayload['contentLanguageId'] ?? null;
                $localeId          = $decodedPayload['localeId'] ?? null;
            }
        }

        $data = [
            'id'   => IdGenerator::sortableId(),
            'feed' => $this->prepareFeedData($exportFeed, $contentLanguageId, $localeId)
        ];

        if (!empty($decodedPayload)) {
            foreach ($decodedPayload as $key => $value) {
                $data['feed']['data']->{$key} = $value;
            }
            $data['executeNow'] = !empty($decodedPayload['executeNow']);
        }

        if (!empty($priority)) {
            $data['feed']['priority'] = $priority;
        }

        return $this->pushExport($data);
    }

    public function exportFile(\stdClass $requestData): bool
    {
        if (!property_exists($requestData, 'id')) {
            throw new Exceptions\NotFound();
        }

        $exportFeed = $this->getEntity($requestData->id);
        if (empty($exportFeed)) {
            throw new Exceptions\NotFound();
        }

        if (empty($exportFeed->get('isActive'))) {
            return false;
        }

        switch ($exportFeed->get('fileType')) {
            case 'csv':
                $configuratorItems = $exportFeed->get('configuratorItems');
                if (empty($configuratorItems[0])) {
                    throw new Exceptions\BadRequest($this->getLanguage()->translate('noConfiguratorItems', 'exceptions', 'ExportFeed'));
                }
                break;
            case 'xlsx':
                if (!empty($exportFeed->get('hasMultipleSheets'))) {
                    if (!empty($sheets = $exportFeed->get('sheets'))) {
                        foreach ($sheets as $sheet) {
                            if (!empty($sheet->get('isActive'))) {
                                break 2;
                            }
                        }
                    }
                    throw new Exceptions\BadRequest($this->getLanguage()->translate('noSheets', 'exceptions', 'ExportFeed'));
                } else {
                    $configuratorItems = $exportFeed->get('configuratorItems');
                    if (empty($configuratorItems[0])) {
                        throw new Exceptions\BadRequest($this->getLanguage()->translate('noConfiguratorItems', 'exceptions', 'ExportFeed'));
                    }
                }
                break;
        }

        $this->getRepository()->fixLocaleIfNecessary($exportFeed->get('id'));

        if (!$this->isValid($exportFeed)) {
            throw new Exceptions\BadRequest($this->getLanguage()->translate('exportFeedIsInvalid', 'exceptions', 'ExportFeed'));
        }

        $contentLanguageId = $requestData->contentLanguageId ?? null;
        $localeId          = $requestData->localeId ?? null;

        $data = [
            'id'   => IdGenerator::sortableId(),
            'feed' => $this->prepareFeedData($exportFeed, $contentLanguageId, $localeId)
        ];

        if (!empty($requestData->ignoreFilter)) {
            $data['feed']['data']->where     = [];
            $data['feed']['data']->whereData = null;
        }

        if (!empty($requestData->entityFilterData)) {
            if (!empty($requestData->entityFilterData->byWhere)) {
                $data['feed']['data']->where = array_merge($data['feed']['data']->where, $requestData->entityFilterData->where);
            } else {
                $data['feed']['data']->where[] = [
                    'type'      => 'in',
                    'attribute' => 'id',
                    'value'     => $requestData->entityFilterData->ids
                ];
            }
        }

        return $this->pushExport($data);
    }

    public function addFields(string $entityName, string $id, array $fields, bool $allLanguages = false): bool
    {
        if (!$this->getAcl()->check('ExportFeed', 'edit')) {
            throw new Exceptions\Forbidden();
        }

        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $exportFeed = $entityName === 'ExportFeed' ? $feed : $feed->get('exportFeed');

        $numberOfHeaders = (int)($exportFeed->get('numberOfHeaders') ?? 0);

        $languageObj = self::getLocalizedLanguage($this->container, $exportFeed->get('localeId'));

        $feedEntity = $feed->get('entity');

        foreach ($fields as $field) {
            $defs = $this->getMetadata()->get("entityDefs.{$feedEntity}.fields.{$field}");

            $type = $field === 'id' ? 'varchar' : $defs['type'] ?? null;
            if (empty($type)) {
                continue;
            }

            $data = array_merge([
                'name'                      => $field,
                'type'                      => 'Field',
                lcfirst($entityName) . 'Id' => $feed->get('id')
            ], $this->buildAllHeadersData($numberOfHeaders, 'name'));

            if (in_array($type, ['link', 'file', 'linkMultiple', 'measure'])) {
                $data['exportBy'] = ['id'];
            }

            if (in_array($type, ['rangeInt', 'rangeFloat'])) {
                $this->createExportConfiguratorItem(array_merge($data, [
                    'name'   => null,
                    'type'   => 'script',
                    'script' => "{{ record['{$field}From'] }} - {{ record['{$field}To'] }} {{ record['{$field}UnitName'] }}"
                ], $this->buildAllHeadersData($numberOfHeaders, 'custom', $languageObj->translate($field, 'fields', $feedEntity))));
                $this->createExportConfiguratorItem(array_merge($data, ['name' => $field . 'From']));
                $this->createExportConfiguratorItem(array_merge($data, ['name' => $field . 'To']));
                if (!empty($defs['measureId'])) {
                    $this->createExportConfiguratorItem(array_merge($data, ['name' => $field . 'Unit', 'exportBy' => ['name']]));
                }
                continue;
            }

            $this->createExportConfiguratorItem($data);

            if ($allLanguages && !empty($this->getConfig()->get('isMultilangActive')) && !empty($defs['isMultilang']) && empty($defs['measureId'])) {
                foreach ($defs['lingualFields'] ?? [] as $languageField) {
                    $this->createExportConfiguratorItem(array_merge($data, ['name' => $languageField]));
                }
            }

            if (in_array($type, ['int', 'float', 'varchar'])) {
                $hasMeasure = !empty($defs['measureId']);
                $hasPrefix  = !empty($defs['prefixEnabled']);

                if ($hasMeasure) {
                    $this->createExportConfiguratorItem(array_merge($data, ['name' => $field . 'Unit', 'exportBy' => ['name']]));
                }

                if ($hasPrefix) {
                    $this->createExportConfiguratorItem(array_merge($data, ['name' => $field . 'Prefix', 'exportBy' => ['name']]));
                }

                if ($hasMeasure || $hasPrefix) {
                    $prefix = $hasPrefix ? "{{ record['{$field}PrefixName'] }} " : '';
                    $unit   = $hasMeasure ? " {{ record['{$field}UnitName'] }}" : '';
                    $this->createExportConfiguratorItem(array_merge($data, [
                        'name'   => null,
                        'type'   => 'script',
                        'script' => "{$prefix}{{ record['{$field}'] }}{$unit}"
                    ], $this->buildAllHeadersData($numberOfHeaders, 'custom', $languageObj->translate('combined' . ucfirst($field), 'fields', $feedEntity))));
                }
            }
        }

        return true;
    }

    /**
     * Adds columns of virtual fields - values a module gives a record on request, described in
     * scopes.<entity>.exportVirtualFields - and of fields of the subtypes, named "<Subtype>_<field>", the same way as
     * columns of fields.
     */
    public function addVirtualFields(string $entityName, string $id, array $fields): bool
    {
        if (!$this->getAcl()->check('ExportFeed', 'edit')) {
            throw new Exceptions\Forbidden();
        }

        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $feedEntity = $feed->get('entity');
        $virtualFields = $this->getMetadata()->get(['scopes', $feedEntity, 'exportVirtualFields'], []);

        $notFound = [];
        foreach ($fields as $field) {
            if (!isset($virtualFields[$field]) && $this->getSubtypeFieldDefs($feedEntity, (string)$field) === null) {
                $notFound[] = $field;
            }
        }

        if (!empty($notFound)) {
            throw new Exceptions\BadRequest(sprintf("Fields cannot be added to a '%s' export feed: '%s'.", (string)$feedEntity, implode("', '", $notFound)));
        }

        $numberOfHeaders = $this->getNumberOfHeaders($feed, $entityName);

        foreach ($fields as $field) {
            $this->createExportConfiguratorItem(array_merge([
                'name'                      => $field,
                'type'                      => 'Field',
                lcfirst($entityName) . 'Id' => $feed->get('id')
            ], $this->buildAllHeadersData($numberOfHeaders, 'name')));
        }

        return true;
    }

    /**
     * The defs of a field of a subtype exported on its supertype under the name "<Subtype>_<field>", null for any other
     * field.
     */
    protected function getSubtypeFieldDefs(string $entityName, string $field): ?array
    {
        return $this->getServiceFactory()->create('ExportConfiguratorItem')->getSubtypeFieldDefs($entityName, $field);
    }

    public function addAttributes(string $entityName, string $id, array $attributesIds, bool $allLanguages = false): bool
    {
        if (!$this->getAcl()->check('ExportFeed', 'edit')) {
            throw new Exceptions\Forbidden();
        }

        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $attributes = $this->getAttributeFieldConverter()->getAttributesRowsByIds($attributesIds);

        $existingIds = [];
        foreach ($attributes as $attribute) {
            $existingIds[] = $attribute['id'];
            if (!empty($attribute['system_name'])) {
                $existingIds[] = $attribute['system_name'];
            }
        }

        $notFound = [];
        foreach ($attributesIds as $attributeId) {
            if (!in_array($attributeId, $existingIds, true)) {
                $notFound[] = $attributeId;
            }
        }

        if (!empty($notFound)) {
            throw new Exceptions\BadRequest(sprintf("Attributes do not exist: '%s'.", implode("', '", $notFound)));
        }

        $feedEntityName = $feed->get('entity');

        $attributesEntityName = $this->getMetadata()->get("scopes.$feedEntityName.primaryEntityId") ?? $feedEntityName;

        $foreign = [];
        foreach ($attributes as $attribute) {
            if ($attribute['entity_id'] !== $attributesEntityName) {
                $foreign[] = sprintf(
                    "'%s' (%s) belongs to '%s'",
                    $attribute['name'],
                    $attribute['system_name'] ?: $attribute['id'],
                    (string)$attribute['entity_id']
                );
            }
        }

        if (!empty($foreign)) {
            throw new Exceptions\BadRequest(
                sprintf("Attributes cannot be added to a '%s' export feed: %s.", (string)$feedEntityName, implode(', ', $foreign))
            );
        }

        // null = include all variants; '' = main language only (no lingual variants)
        $contentLanguageCode = $allLanguages ? null : '';

        foreach ($this->prepareConfiguratorItemDataForAttributes($feed, $attributesIds, $contentLanguageCode) as $row) {
            $this->createExportConfiguratorItem($row);
        }

        return true;
    }

    /**
     * $headerOverride replaces the default per-header 'name' seeding (see buildAllHeadersData()) -
     * used when expanding an existing 'allAttributes' item (getPreparedConfiguratorItems()), so each
     * expanded attribute carries THAT item's own configured header choice (e.g. 'systemName') rather
     * than always defaulting to 'name'.
     */
    public function prepareConfiguratorItemDataForAttributes(Entity $feed, array $attributesIds, ?string $contentLanguageCode = null, ?array $headerOverride = null): array
    {
        $result = [];

        $numberOfHeaders = $this->getNumberOfHeaders($feed, $feed->getEntityName());
        $headerData      = $headerOverride ?? $this->buildAllHeadersData($numberOfHeaders, 'name');

        $feedEntityName = $feed->get('entity');

        $feedEntity = $this->getEntityManager()->getRepository($feedEntityName)->get();

        foreach ($this->getAttributeFieldConverter()->getAttributesRowsByIds($attributesIds) as $attribute) {
            if (!empty($attribute['channel_name'])) {
                $attribute['name'] .= ' / ' . $attribute['channel_name'];
            }
            $attributesDefs = [];
            $this->getAttributeFieldConverter()->convert($feedEntity, $attribute, $attributesDefs);
            foreach ($attributesDefs as $field => $fieldDefs) {
                // When content language is set, filter multilingual attribute field variants.
                // code='' means main language: keep main fields, drop all variants.
                // code='de_DE' means specific language: drop main fields, keep matching variant only.
                if ($contentLanguageCode !== null) {
                    if (!empty($fieldDefs['isMultilang']) && $contentLanguageCode !== '') {
                        continue;
                    }
                    if (!empty($fieldDefs['multilangField'])) {
                        if (($fieldDefs['multilangLocale'] ?? null) !== $contentLanguageCode) {
                            continue;
                        }
                    }
                }

                $data = array_merge([
                    'name'                                 => $field,
                    'type'                                 => 'Field',
                    'entityAttributeId'                    => $attribute['id'],
                    lcfirst($feed->getEntityName()) . 'Id' => $feed->get('id'),
                ], $headerData);

                if (in_array($fieldDefs['type'], ['link', 'linkMultiple', 'file'])) {
                    $data['exportBy'] = [$fieldDefs['foreignName'] ?? 'name'];
                }

                if (in_array($fieldDefs['type'], ['rangeInt', 'rangeFloat'])) {
                    for ($k = 1; $k <= $numberOfHeaders; $k++) {
                        if ($data["headerProperty$k"] === 'name') {
                            $data["headerProperty$k"] = 'custom';
                            $data["headerText$k"]     = $fieldDefs['detailViewLabel'] ?? $fieldDefs['label'];
                        }
                    }

                    $result[] = array_merge($data, [
                        'name'   => null,
                        'type'   => 'script',
                        'script' => "{{ record['{$field}From'] }} - {{ record['{$field}To'] }} {{ record['{$field}UnitName'] }}",
                    ]);

                    continue;
                } else if (!empty($fieldDefs['combinedField'])) {
                    $result[] = $data;

                    $hasMeasure = !empty($fieldDefs['measureId']);
                    $hasPrefix  = !empty($fieldDefs['prefixEnabled']);
                    $prefix     = $hasPrefix ? "{{ record['{$field}PrefixName'] }} " : '';
                    $unit       = $hasMeasure ? " {{ record['{$field}UnitName'] }}" : '';

                    for ($k = 1; $k <= $numberOfHeaders; $k++) {
                        if ($data["headerProperty$k"] === 'name') {
                            $data["headerProperty$k"] = 'custom';
                            $data["headerText$k"]     = $fieldDefs['detailViewLabel'] ?? $fieldDefs['label'];
                        }
                    }

                    $result[] = array_merge($data, [
                        'name'   => null,
                        'type'   => 'script',
                        'script' => "{$prefix}{{ record['{$field}'] }}{$unit}",
                    ]);
                    continue;
                }

                $result[] = $data;
            }
        }

        return $result;
    }

    public function addAllAttributes(string $entityName, string $id): bool
    {
        if (!$this->getAcl()->check('ExportFeed', 'edit')) {
            throw new Exceptions\Forbidden();
        }

        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $exists = $this->getEntityManager()->getRepository('ExportConfiguratorItem')
            ->where([
                'type'                      => 'allAttributes',
                lcfirst($entityName) . 'Id' => $feed->get('id'),
            ])
            ->findOne();

        if (!empty($exists)) {
            throw new Exceptions\BadRequest($this->getLanguage()->translate('allAttributesAlreadyAdded', 'labels', 'ExportFeed'));
        }

        $data = array_merge([
            'name'                      => null,
            'type'                      => 'allAttributes',
            lcfirst($entityName) . 'Id' => $feed->get('id'),
            'channels'                  => ['withoutChannel'],
        ], $this->buildAllHeadersData($this->getNumberOfHeaders($feed, $entityName), 'name'));

        $this->createExportConfiguratorItem($data);

        return true;
    }

    public function addFixed(string $entityName, string $id): bool
    {
        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $this->createExportConfiguratorItem(array_merge([
            'type'                      => 'Fixed value',
            lcfirst($entityName) . 'Id' => $feed->get('id')
        ], $this->buildAllHeadersData($this->getNumberOfHeaders($feed, $entityName), 'custom', 'Fixed value')));

        return true;
    }

    public function addScript(string $entityName, string $id): bool
    {
        if (!in_array($entityName, ['ExportFeed', 'Sheet'])) {
            throw new Exceptions\BadRequest('Wrong entity name');
        }

        $feed = $this->getEntityManager()->getRepository($entityName)->get($id);
        if (empty($feed)) {
            return false;
        }

        $this->createExportConfiguratorItem(array_merge([
            'type'                      => 'script',
            'script'                    => '{{ configuration.type }} {{ record.id }} {{ record.name }}',
            lcfirst($entityName) . 'Id' => $feed->get('id')
        ], $this->buildAllHeadersData($this->getNumberOfHeaders($feed, $entityName), 'custom', 'Script')));

        return true;
    }

    public function removeAllItems(string $entityType, string $id): bool
    {
        $this->getRepository()->removeConfiguratorItems($entityType, $id);

        return true;
    }

    protected function createExportConfiguratorItem(array $data): void
    {
        $item = $this->getEntityManager()->getRepository('ExportConfiguratorItem')->get();
        $item->set($data);
        try {
            $this->getEntityManager()->saveEntity($item);
        } catch (Exceptions\NotUnique $e) {
        }
    }

    /**
     * Resolves the ExportFeed whose numberOfHeaders governs $feed's headers - $feed itself when
     * it already is the ExportFeed, or its parent feed when it's a Sheet (numberOfHeaders only
     * exists on ExportFeed - see Resources/metadata/entityDefs/ExportFeed.json).
     */
    protected function getNumberOfHeaders(Entity $feed, string $entityName): int
    {
        $exportFeed = $entityName === 'ExportFeed' ? $feed : $feed->get('exportFeed');

        return (int)($exportFeed->get('numberOfHeaders') ?? 0);
    }

    /**
     * Builds headerProperty1..headerPropertyN (and, when $headerTextValue is given, headerText1..
     * headerTextN) so that addFields()/addAttributes()/addAllAttributes()/addFixed()/addScript()
     * seed the SAME default across every configured header row, not just header 1 - matching what
     * prepareColumnNameForIndex() would otherwise only fall back to at export/display time for the
     * un-seeded rows.
     */
    protected function buildAllHeadersData(int $numberOfHeaders, string $headerProperty, ?string $headerTextValue = null): array
    {
        $data = [];
        for ($k = 1; $k <= $numberOfHeaders; $k++) {
            $data["headerProperty$k"] = $headerProperty;
            if ($headerTextValue !== null) {
                $data["headerText$k"] = $headerTextValue;
            }
        }

        return $data;
    }

    public function readEntity(string $id, ?string $withRelationships = null): ?IEntity
    {
        $this->getRepository()->fixLocaleIfNecessary($id);

        return parent::readEntity($id, $withRelationships);
    }

    public function findLinkedEntities($id, $link, $params)
    {
        if ($link === 'configuratorItems' && !empty($exportFeed = $this->getEntity($id))) {
            $this->getRepository()->fixLocaleIfNecessary($exportFeed->get('id'));
            $this->putAttributesToMetadata($id);
        }

        return parent::findLinkedEntities($id, $link, $params);
    }

    public function prepareEntityForOutput(Entity $entity)
    {
        parent::prepareEntityForOutput($entity);

        if ($entity->get('type') === 'simple') {
            $entity->set('convertCollectionToString', true);
            $entity->set('convertRelationsToString', true);
        }

        if (!empty($entity->get('localeId'))) {
            $locale = $this->getEntityManager()->getEntity('Locale', $entity->get('localeId'));
            if (!empty($locale)) {
                $entity->set('localeName', $locale->get('name'));
            }
        }
    }

    /**
     * The export type of the feed: the class set as className in app.exportTypes.<type>.
     */
    public function getExportType(string $type, ?array $data = null): AbstractExportType
    {
        $className = $this->getMetadata()->get(['app', 'exportTypes', $type, 'className']);
        if (empty($className) || !is_a($className, AbstractExportType::class, true)) {
            throw new Exceptions\BadRequest("No such export type '$type'.");
        }

        $res = $this->getEntityManager()->getContainer()->get($className);
        if ($data) {
            $res->setData($data);
        }

        return $res;
    }

    public function prepareFeedDataConfiguration(Entity $sheet, ?string $contentLanguageCode = null, ?string $contentLocaleId = null): array
    {
        if ($sheet->getEntityName() === 'ExportFeed') {
            /** @var ExportFeedEntity $feed */
            $feed       = $sheet;
            $entityName = $sheet->get('entity');
        } else {
            /** @var ExportFeedEntity $feed */
            $feed       = $sheet->get('exportFeed');
            $entityName = $sheet->get('entity');
        }

        $configuration = [];

        /** @var \Export\Services\ExportConfiguratorItem $eciService */
        $eciService = $this->container->get('serviceFactory')->create('ExportConfiguratorItem');

        $effectiveLocaleId = $contentLocaleId ?? $feed->get('localeId');
        $numberOfHeaders   = (int)($feed->get('numberOfHeaders') ?? 0);

        foreach ($this->getPreparedConfiguratorItems($feed, $sheet, $entityName, $contentLanguageCode, $effectiveLocaleId) as $item) {
            $columnNames = $eciService->prepareColumnNames($item, $numberOfHeaders, $effectiveLocaleId);

            $row = [
                'id'                        => $item->get('id'),
                'columnType'                => $item->get('headerProperty1'),
                // 'column' is the correlation key Convertor::convert()/AbstractExportType key every
                // record's per-column value and the cache file by - the LAST configured header (not
                // the first), since it's the one closest to the actual data.
                'column'                    => end($columnNames) ?: '',
                'headers'                   => $columnNames,
                'template'                  => $feed->get('template'),
                'emptyValue'                => $feed->get('emptyValue'),
                'nullValue'                 => $feed->get('nullValue'),
                'markForNoRelation'         => $feed->get('markForNoRelation'),
                'markForUnlinkedAttribute'  => $feed->get('markForUnlinkedAttribute'),
                'thousandSeparator'         => $feed->getThousandSeparator(),
                'decimalMark'               => $feed->getDecimalMark(),
                'fieldDelimiterForRelation' => $feed->get('fieldDelimiterForRelation'),
                'convertCollectionToString' => !empty($feed->get('convertCollectionToString')),
                'convertRelationsToString'  => !empty($feed->get('convertRelationsToString')),
                'exportIntoSeparateColumns' => $item->get('exportIntoSeparateColumns'),
                'exportBy'                  => $item->get('exportBy'),
                'mask'                      => $item->get('mask'),
                'searchFilter'              => $item->get('searchFilter'),
                'offsetRelation'            => $item->get('offsetRelation'),
                'limitRelation'             => $item->get('limitRelation'),
                'sortFieldRelation'         => $item->get('sortFieldRelation'),
                'sortOrderRelation'         => $item->get('sortOrderRelation'),
                'type'                      => $item->get('type'),
                'fixedValue'                => $item->get('fixedValue'),
                'zip'                       => !empty($item->get('zip')),
                'fileNameTemplate'          => $item->get('fileNameTemplate'),
                'attributeValue'            => $item->get('attributeValue'),
                'entity'                    => $entityName,
                'sortOrderField'            => $sheet->get('sortOrderField'),
                'sortOrderDirection'        => $sheet->get('sortOrderDirection'),
                'script'                    => $item->get('script') ?? null,
                'entityAttributeId'         => $item->get('entityAttributeId') ?? null,
                'exportStaticListLabel'     => $item->get('exportStaticListLabel'),
                'localeId'                  => $effectiveLocaleId,
            ];
            if ($feed->get('type') === 'simple') {
                $row['convertCollectionToString'] = true;
                $row['convertRelationsToString']  = true;
            }

            if ($item->get('type') === 'Field') {
                $fieldName    = $item->get('name');
                $row['field'] = $fieldName;

                if (!empty($contentLanguageCode) && !empty($fieldName)) {
                    // Redirect language-neutral multilingual field to its language-specific variant.
                    // Language-pinned items (those already with a multilangLocale) are left untouched.
                    // Items generated from allAttributes with selectedLanguageOnly=false already carry
                    // the correct field name for each language variant and must not be redirected.
                    $fieldDefs = $this->getMetadata()->get("entityDefs.$entityName.fields.$fieldName")
                        ?? $eciService->getSubtypeFieldDefs($entityName, (string)$fieldName);
                    if (!empty($fieldDefs['isMultilang']) && !property_exists($item, 'skipLanguageRedirect')) {
                        $row['field'] = $fieldName . ucfirst(Language::languageToField($contentLanguageCode));
                        $item->set('name', $row['field']);
                        $columnNames    = $eciService->prepareColumnNames($item, $numberOfHeaders, $effectiveLocaleId);
                        $row['column']  = end($columnNames) ?: '';
                        $row['headers'] = $columnNames;
                    }

                    // Redirect language-neutral multilingual fields inside exportBy to their
                    // language-specific variants. exportBy fields live on the foreign entity.
                    $exportBy = $item->get('exportBy');
                    if (!empty($exportBy) && is_array($exportBy)) {
                        $foreignEntityName = $this->getMetadata()->get("entityDefs.$entityName.links.$fieldName.entity")
                            ?? $fieldDefs['entity'] ?? null;
                        if (!empty($foreignEntityName)) {
                            $suffix          = ucfirst(Language::languageToField($contentLanguageCode));
                            $row['exportBy'] = array_map(function (string $byField) use ($foreignEntityName, $suffix): string {
                                $byFieldDefs = $this->getMetadata()->get("entityDefs.$foreignEntityName.fields.$byField");
                                if (!empty($byFieldDefs['isMultilang'])) {
                                    return $byField . $suffix;
                                }
                                return $byField;
                            }, $exportBy);
                        }
                    }
                }
            }

            $configuration[] = $row;
        }

        return $configuration;
    }

    public function prepareFeedData(ExportFeedEntity $feed, ?string $contentLanguageId = null, ?string $localeId = null): array
    {
        $result = $feed->toArray();
        // a new export feed has no data yet, the export types read the settings from it
        $result['data'] = (object)($result['data'] ?? []);
        foreach ($this->getFeedSettings($feed) as $name => $value) {
            $result[$name]         = $value;
            $result['data']->$name = $value;
        }

        // Runtime locale overrides the feed's saved locale for formatting and column labels.
        $effectiveLocaleId = $localeId ?? $feed->get('localeId');
        if ($effectiveLocaleId !== $feed->get('localeId')) {
            $localeEntity                = $this->getEntityManager()->getEntity('Locale', $effectiveLocaleId);
            $result['decimalMark']       = $result['data']->decimalMark = $localeEntity ? ($localeEntity->get('decimalMark') ?? '.') : '.';
            $result['thousandSeparator'] = $result['data']->thousandSeparator = $localeEntity ? ($localeEntity->get('thousandSeparator') ?? '') : '';
        } else {
            $result['decimalMark']       = $result['data']->decimalMark = $feed->getDecimalMark();
            $result['thousandSeparator'] = $result['data']->thousandSeparator = $feed->getThousandSeparator();
        }

        $result['fileType'] = $feed->get('fileType');

        // Runtime contentLanguageId overrides the saved one on the feed.
        $effectiveContentLanguageId = $contentLanguageId ?? $feed->get('contentLanguageId');

        $contentLanguageCode = null;
        $contentLocaleId     = $effectiveLocaleId;
        if (!empty($effectiveContentLanguageId)) {
            $contentLanguageCode                 = $this->resolveContentLanguageCode($effectiveContentLanguageId);
            $result['data']->contentLanguageId   = $effectiveContentLanguageId;
            $result['data']->contentLanguageCode = $contentLanguageCode;
            $result['data']->contentLocaleId     = $contentLocaleId;
        }

        if (!empty($feed->get('hasMultipleSheets'))) {
            $sheets = $this->findLinkedEntities($feed->get('id'), 'sheets', ['maxSize' => \PHP_INT_MAX, 'sortBy' => 'sortOrder']);
            foreach ($sheets['collection'] as $sheet) {
                if (empty($sheet->get('isActive'))) {
                    continue;
                }
                $result['sheets'][] = [
                    'name'               => $sheet->get('name'),
                    'entity'             => $sheet->get('entity'),
                    'sortOrderField'     => $sheet->get('sortOrderField'),
                    'sortOrderDirection' => $sheet->get('sortOrderDirection'),
                    'data'               => $sheet->get('data'),
                    'configuration'      => $this->prepareFeedDataConfiguration($sheet, $contentLanguageCode, $contentLocaleId)
                ];
            }
        } else {
            $result['data']->configuration = json_decode(json_encode($this->prepareFeedDataConfiguration($feed, $contentLanguageCode, $contentLocaleId)));
        }

        // the headers of the HTTP request of the feed
        $result['httpHeaders'] = [];
        if ($feed->get('type') === 'http') {
            foreach ($feed->get('exportHttpHeaders') ?? [] as $header) {
                $result['httpHeaders'][] = [
                    'key'   => $header->get('name'),
                    'value' => $header->get('value'),
                ];
            }
        }

        return $this
            ->getEventManager()
            ->dispatch('ExportFeedService', 'prepareFeedData', new Event(['feed' => $feed, 'result' => $result]))
            ->getArgument('result');
    }

    /**
     * The settings of the feed that the export types read from the feed data: the settings of the file format and
     * the settings of the type of the feed.
     */
    protected function getFeedSettings(ExportFeedEntity $feed): array
    {
        $settings = [];
        foreach (self::FORMAT_FIELDS as $field) {
            $settings[$field] = $feed->get($field);
        }

        $subtypeRecord = $feed->getSubtype();
        if (empty($subtypeRecord)) {
            return $settings;
        }

        foreach ($this->getMetadata()->get(['entityDefs', $subtypeRecord->getEntityName(), 'fields'], []) as $field => $defs) {
            if (empty($defs['type']) || !empty($defs['supertypeField']) || !empty($defs['notStorable'])) {
                continue;
            }

            $attribute = in_array($defs['type'], ['link', 'file']) ? $field . 'Id' : $field;
            $settings[$attribute] = $subtypeRecord->get($attribute);
        }

        return $settings;
    }

    protected function resolveContentLanguageCode(string $contentLanguageId): ?string
    {
        $language = $this->getEntityManager()->getEntity('Language', $contentLanguageId);
        if (empty($language)) {
            return null;
        }

        return $language->get('role') === 'main' ? '' : $language->get('code');
    }

    public function pushExport(array $data): bool
    {
        $name = $this->getLanguage()->translate('createExportJobs', 'additionalTranslates', 'ExportFeed');
        $name = sprintf($name, $data['feed']['name']);

        $priority = empty($data['feed']['priority']) ? 'Normal' : (string)$data['feed']['priority'];

        $this->getRepository()->updateLastTime($data['feed']['id'], new \DateTime());

        if (!empty($data['executeNow'])) {
            $data['ownerUserId'] = $this->getUser()->get('id');
            $data['priority']    = AbstractExportType::PRIORITIES[$priority];
            $this->container->get(ExportJobCreator::class)->runNow($data);
        } else {
            $data['exportJobCreatorId'] = Util::generateId();
            $jobEntity                  = $this->getEntityManager()->getEntity('Job');
            $jobEntity->set([
                'name'        => $name,
                'type'        => 'ExportJobCreator',
                'payload'     => $data,
                'priority'    => AbstractExportType::PRIORITIES[$priority],
                'ownerUserId' => $this->getUser()->get('id')
            ]);
            $this->getEntityManager()->saveEntity($jobEntity);
        }

        return true;
    }

    /**
     * @param string $templateName
     *
     * @return string|null
     */
    public function getOriginTemplate(string $template): ?string
    {
        if (!empty($className = $this->getMetadata()->get(['app', 'templateLoaders', $template]))) {
            if (is_a($className, AbstractTemplate::class, true)) {
                $templateClass = $this->container->get($className);

                return $templateClass->loadTemplateFromFile();
            }
        }

        return null;
    }

    public function getAvailableTemplates(array $data): array
    {
        $result = [];

        foreach ($this->getMetadata()->get(['app', 'templateLoaders'], []) as $name => $className) {
            if (is_a($className, AbstractTemplate::class, true)) {
                $templateClass = $this->container->get($className);

                if ($templateClass->isTemplateCompatible($data)) {
                    $result[] = ['template' => $name, 'name' => $templateClass->getName()];
                }
            }
        }

        return $result;
    }

    public function directExportFile(\stdClass $requestData): bool
    {
        if (!property_exists($requestData, 'fileType') || empty($scope = $requestData->scope)) {
            throw new Exceptions\BadRequest();
        }

        if (empty($requestData->exportAllField) && empty($requestData->fieldList)) {
            throw new Exceptions\BadRequest();
        }

        if (!in_array($requestData->fileType, ['csv', 'xlsx'])) {
            throw new Exceptions\BadRequest();
        }

        $baseConfiguration = [
            'columnType'                => 'name',
            'column'                    => '',
            'template'                  => NULL,
            'emptyValue'                => '',
            'nullValue'                 => 'Null',
            'markForNoRelation'         => 'Null',
            'markForUnlinkedAttribute'  => 'N/A',
            'decimalMark'               => ',',
            'fieldDelimiterForRelation' => '|',
            'convertCollectionToString' => true,
            'convertRelationsToString'  => true,
            'exportIntoSeparateColumns' => false,
            'exportBy'                  => [],
            'offsetRelation'            => 0,
            'limitRelation'             => 20,
            'sortFieldRelation'         => '',
            'sortOrderRelation'         => 'ASC',
            'type'                      => 'Field',
            'zip'                       => false,
            'entity'                    => $scope,
            'sortOrderField'            => '',
            'thousandSeparator'         => null,
            'sortOrderDirection'        => '',
            'field'                     => '',
        ];

        $entityDefs = $requestData->fieldDefs
            ? json_decode(json_encode($requestData->fieldDefs), true)
            : $this->getMetadata()->get(['entityDefs', $scope, 'fields'], []);

        $configuration = [];

        foreach ($entityDefs as $field => $fieldDefs) {
            if (!empty($fieldDefs['attributeId']) && in_array($fieldDefs['type'] ?? null, ['int', 'float', 'varchar'])
                && !empty($fieldDefs['combinedField'])) {
                // Add field for attribute script
                $parts = explode(' ', $fieldDefs['label']);
                array_pop($parts);
                $entityDefs['combined' . ucfirst($field)] = [
                    'attributeId'            => $fieldDefs['attributeId'],
                    'label'                  => join(' ', $parts),
                    'mainField'              => $field,
                    'measureId'              => $fieldDefs['measureId'] ?? null,
                    'prefixEnabled'          => $fieldDefs['prefixEnabled'] ?? false,
                    'attributeCombinedField' => true,
                ];
            }
        }

        foreach ($entityDefs as $field => $fieldDefs) {
            // a field of a subtype is not a field of the entity, its defs are taken from the subtype
            if (empty($fieldDefs['type'])) {
                $fieldDefs = $this->getSubtypeFieldDefs($scope, (string)$field);
                if ($fieldDefs === null) {
                    continue;
                }
            }

            if (!empty($fieldDefs['exportDisabled'])) {
                continue;
            }

            if (empty($requestData->exportAllField) && !in_array($field, $requestData->fieldList)) {
                continue;
            }

            $item           = $baseConfiguration;
            $item['field']  = $field;
            $item['id']     = Util::generateId();
            $item['column'] = $this->getLanguage()->translate($field, 'fields', $scope);

            if (!empty($this->getMetadata()->get(['scopes', $scope, 'exportVirtualFields', $field]))) {
                $item['column'] = $fieldDefs['label'] ?? $this->getMetadata()->get(['scopes', $scope, 'exportVirtualFields', $field, 'label']);
            }

            if (in_array($fieldDefs['type'], ['link', 'linkMultiple'])) {
                $item['exportBy'] = ['name'];
            }

            if ($fieldDefs['type'] == 'file') {
                $item['exportBy'] = ['downloadUrl'];
            }

            if (!empty($fieldDefs['attributeId'])) {
                $item['entityAttributeId'] = $fieldDefs['attributeId'];
                $item['column']            = $fieldDefs['label'];
                if (!empty($fieldDefs['channelName'])) {
                    $item['column'] = "{$fieldDefs['label']} / {$fieldDefs['channelName']}";
                }
            }

            if (!empty($fieldDefs['attributeCombinedField']) ||
                (empty($fieldDefs['attributeId']) && !empty($fieldDefs['combinedField']))) {
                $item['type'] = 'script';
                $mainField    = $fieldDefs['mainField'];
                $hasPrefix    = !empty($fieldDefs['prefixEnabled']);
                $hasMeasure   = !empty($fieldDefs['measureId']);

                if ($hasPrefix && $hasMeasure) {
                    $item['script'] = "{{ record['{$mainField}PrefixName'] }} {{ record['{$mainField}'] }} {{ record['{$mainField}UnitName'] }}";
                } elseif ($hasPrefix) {
                    $item['script'] = "{{ record['{$mainField}PrefixName'] }} {{ record['{$mainField}'] }}";
                } else {
                    $item['script'] = "{{ record['{$mainField}'] }} {{ record['{$mainField}UnitName'] }}";
                }
            }

            if (in_array($fieldDefs['type'] ?? null, ['rangeInt', 'rangeFloat'])) {
                $item['type']   = 'script';
                $item['script'] = "{{ record['{$field}From'] }} - {{ record['{$field}To'] }} {{ record['{$field}UnitName'] }}";
            }

            $configuration[] = (object)$item;
        }

        $data = [
            'id'   => Util::generateId(),
            'feed' => [
                'id'                        => 'no-such-id',
                'name'                      => $scope . ' on ' . date('Y-m-d H:i:s'),
                'limit'                     => 2000,
                'separateJob'               => false,
                'type'                      => 'simple',
                'fileType'                  => $requestData->fileType,
                'numberOfHeaders'           => 1,
                'csvFieldDelimiter'         => ';',
                'csvTextQualifier'          => 'doubleQuote',
                'entity'                    => $scope,
                'convertCollectionToString' => true,
                'delimiter'                 => '~',
                'emptyValue'                => '',
                'nullValue'                 => 'Null',
                'markForNoRelation'         => 'Null',
                'markForUnlinkedAttribute'  => 'N/A',
                'decimalMark'               => ',',
                'thousandSeparator'         => null,
                'priority'                  => 'Crucial',
                'data'                      => (object)[
                    'where'                     => [],
                    'whereData'                 => [],
                    'whereScope'                => $scope,
                    'numberOfHeaders'           => 1,
                    'csvFieldDelimiter'         => ';',
                    'csvTextQualifier'          => 'doubleQuote',
                    'entity'                    => $scope,
                    'convertCollectionToString' => true,
                    'delimiter'                 => '~',
                    'convertRelationsToString'  => true,
                    'fieldDelimiterForRelation' => '|',
                    'emptyValue'                => '',
                    'nullValue'                 => 'Null',
                    'markForNoRelation'         => 'Null',
                    'markForUnlinkedAttribute'  => 'N/A',
                    'decimalMark'               => ',',
                    'thousandSeparator'         => NULL,
                    'exportByMaxDepth'          => '1',
                    'configuration'             => $configuration
                ]
            ]
        ];

        if (!empty($requestData->entityFilterData)) {
            if (!empty($requestData->entityFilterData->byWhere)) {
                $data['feed']['data']->where = array_merge($data['feed']['data']->where, $requestData->entityFilterData->where);
            } else {
                $data['feed']['data']->where[] = [
                    'type'      => 'in',
                    'attribute' => 'id',
                    'value'     => $requestData->entityFilterData->ids
                ];
            }
        }

        return $this->pushExport($data);
    }

    protected function isEntityUpdated(Entity $entity, \stdClass $data): bool
    {
        return true;
    }

    protected function getFieldsThatConflict(Entity $entity, \stdClass $data): array
    {
        return [];
    }

    public function duplicateSheets(Entity $entity, Entity $duplicatingEntity): void
    {
        if (empty($items = $duplicatingEntity->get('sheets')) || count($items) === 0) {
            return;
        }

        foreach ($items as $item) {
            $data                         = $item->toArray();
            $data['_duplicatingEntityId'] = $item->get('id');
            $data['exportFeedId']         = $entity->get('id');

            unset($data['id']);
            unset($data['createdAt']);
            unset($data['modifiedAt']);
            unset($data['createdById']);
            unset($data['modifiedById']);

            $this->getServiceFactory()->create('Sheet')->createEntity((object)$data);
        }
    }

    public function verifyFeedByCode(string $code)
    {
        $exportFeed = $this->getRepository()->where(['code' => $code])->findOne();
        if (empty($exportFeed)) {
            return 'Export Feed code is invalid';
        }
        if (!$this->getAcl()->check($exportFeed, 'read')) {
            return 'You do not have access to this Export Feed';
        }

        $hasIdColumn = false;
        foreach ($exportFeed->configuratorItems as $configuratorItem) {
            if ($configuratorItem->get('headerText1') == 'ID' || ($configuratorItem->get('name') == 'id' && empty($configuratorItem->get('headerText1')))) {
                $hasIdColumn = true;
                break;
            }
        }

        if (!$hasIdColumn) {
            return 'This export feed has no ID column';
        }

        return 'Export feed is correctly configured';
    }

    public function getData($exportFeedCode, $offset)
    {
        $exportFeed = $this->getRepository()->where(['code' => $exportFeedCode])->findOne();
        if (empty($exportFeed)) {
            throw new Exceptions\NotFound();
        }
        if (!$this->getAcl()->check($exportFeed, 'read')) {
            throw new Exceptions\Forbidden();
        }
        $data = [
            'id'                => Util::generateId(),
            'feed'              => $this->prepareFeedData($exportFeed),
            'disableCacheChunk' => true
        ];

        $data['offset'] = !empty($offset) ? (int)$offset : 0;
        $data['limit']  = empty($data['feed']['limit']) ? \PHP_INT_MAX : $data['feed']['limit'];

        $exportService = $this->getExportType($data['feed']['type']);
        $exportService->setData($data);

        return [
            "total"      => $exportService->getTotal(),
            "urlColumns" => $exportService->getUrlColumns(),
            "records"    => $exportService->exportEasyCatalogJson(),
        ];
    }

    public function isValid(ExportFeedEntity $exportFeed): bool
    {
        if (empty($exportFeed->get('localeId')) || empty($this->getEntityManager()->getEntity('Locale', $exportFeed->get('localeId')))) {
            return false;
        }

        if (empty($exportFeed->get('folderId')) || empty($this->getEntityManager()->getEntity('Folder', $exportFeed->get('folderId')))) {
            return false;
        }

        $entityName = $exportFeed->get('entity');

        if (empty($this->getMetadata()->get("scopes.$entityName.type"))) {
            return false;
        }

        $this->putAttributesToMetadata($exportFeed->get('id'));

        foreach ($this->getPreparedConfiguratorItems($exportFeed, $exportFeed, $entityName) as $item) {
            if (!in_array($item->get('type'), ['Field'])) {
                continue;
            }
            if ($item->get('name') === 'id') {
                continue;
            }
            // a virtual field is not a field of the entity, a module describes it for the export
            $fieldDefs = $this->getMetadata()->get("entityDefs.$entityName.fields.{$item->get('name')}")
                ?? $this->getMetadata()->get(['scopes', $entityName, 'exportVirtualFields', $item->get('name')])
                ?? $this->getSubtypeFieldDefs($entityName, (string)$item->get('name'));
            if (empty($fieldDefs)) {
                return false;
            }
        }

        return true;
    }

    public function putAttributesToMetadata(string $exportFeedId, ?array $feedData = null): void
    {
        if ($feedData) {
            $feedData = json_decode(json_encode($feedData), true);
        }

        $exportFeed = $this->getEntityManager()->getEntity('ExportFeed', $exportFeedId);

        if (empty($exportFeed)) {
            if ($feedData === null) {
                return;
            }
            $entityName = $feedData['entity'];
            $language   = $this->container->get('language');
        } else {
            $entityName           = $exportFeed->get('entity');
            $language             = self::getLocalizedLanguage($this->container, $exportFeed->get('localeId'));
            $hadLocaleIdOverride  = array_key_exists('localeId', $GLOBALS);
            $previousLocaleId     = $GLOBALS['localeId'] ?? null;
            $GLOBALS['localeId']  = $exportFeed->get('localeId');
        }

        if (!empty($exportFeed) && !empty($exportFeed->get('hasMultipleSheets'))) {
            if ($feedData) {
                foreach ($feedData['sheets'] ?? [] as $sheet) {
                    $attributesIds = array_column($sheet['configuration'], 'entityAttributeId');
                    $attributesIds = array_values(array_unique(array_filter($attributesIds)));
                    if (!empty($attributesIds)) {
                        $attributes = $this->getEntityManager()->getRepository('Attribute')->getAttributesByIds($attributesIds);
                        foreach ($attributes as $row) {
                            $this->putAttributeToMetadata($sheet['entity'], $language, $row);
                        }
                    }
                }
            } else {
                foreach ($exportFeed->get('sheets') ?? [] as $sheet) {
                    $items         = $this->getPreparedConfiguratorItems($exportFeed, $sheet, $sheet->get('entity'));
                    $attributesIds = array_column($items->toArray(), 'entityAttributeId');
                    $attributesIds = array_values(array_unique(array_filter($attributesIds)));
                    if (!empty($attributesIds)) {
                        $attributes = $this->getEntityManager()->getRepository('Attribute')->getAttributesByIds($attributesIds);
                        foreach ($attributes as $row) {
                            $this->putAttributeToMetadata($sheet->get('entity'), $language, $row);
                        }
                    }
                }
            }
        } elseif (!empty($entityName) && $this->getMetadata()->get("scopes.$entityName.hasAttribute")) {
            if ($feedData) {
                $attributesIds = array_column($feedData['data']['configuration'] ?? [], 'entityAttributeId');
                $attributesIds = array_values(array_unique(array_filter($attributesIds)));
            } else {
                $items         = $this->getPreparedConfiguratorItems($exportFeed, $exportFeed, $entityName);
                $attributesIds = array_column($items->toArray(), 'entityAttributeId');
                $attributesIds = array_values(array_unique(array_filter($attributesIds)));
            }

            $attributes = $this->getEntityManager()->getRepository('Attribute')->getAttributesByIds($attributesIds);
            foreach ($attributes as $row) {
                $this->putAttributeToMetadata($entityName, $language, $row);
            }
        }

        if (isset($hadLocaleIdOverride)) {
            if ($hadLocaleIdOverride) {
                $GLOBALS['localeId'] = $previousLocaleId;
            } else {
                unset($GLOBALS['localeId']);
            }
        }
    }

    public function putAttributeToMetadata(string $entityName, Language $language, array $attributeRow): void
    {
        $attributesDefs = [];
        if (!empty($attributeRow['channel_name'])) {
            $attributeRow['name'] = $attributeRow['name'] . ' / ' . $attributeRow['channel_name'];
        }

        $this
            ->getAttributeFieldConverter()
            ->convert($this->getEntityManager()->getEntity($entityName), $attributeRow, $attributesDefs);

        foreach ($attributesDefs as $name => $attributeDefs) {
            $this
                ->getMetadata()
                ->set('entityDefs', $entityName, ['fields' => [$name => $attributeDefs]]);

            $language->set($entityName, 'fields', $name, $attributeDefs['label']);
        }
    }

    protected function getPreparedConfiguratorItems(Entity $feed, Entity $sheet, string $entityName, ?string $contentLanguageCode = null, ?string $effectiveLocaleId = null): EntityCollection
    {
        $items = $this->getEntityManager()->getRepository('ExportConfiguratorItem')
            ->where([
                lcfirst($sheet->getEntityName()) . 'Id' => $sheet->get('id'),
            ])
            ->order('sortOrder')
            ->find();

        $numberOfHeaders = $this->getNumberOfHeaders($feed, $feed->getEntityName());

        $collection = new EntityCollection([], 'ExportConfiguratorItem');
        foreach ($items as $item) {
            if ($item->get('type') === 'allAttributes') {
                $attributesIds = $this->getEntityManager()->getRepository('Attribute')->getAllAttributesIdsForEntity(
                    $entityName,
                    $feed->get('data')->where ?? [],
                    $item->get('channels')
                );

                if (empty($attributesIds)) {
                    continue;
                }

                // When selectedLanguageOnly is false, expand all language variants regardless of contentLanguageCode.
                $effectiveCode = $item->get('selectedLanguageOnly') ? $contentLanguageCode : null;

                // Propagate THIS allAttributes item's own header configuration (e.g. headerProperty1
                // = 'systemName') onto every attribute it expands into, instead of defaulting to 'name'.
                $headerOverride = [];
                for ($k = 1; $k <= $numberOfHeaders; $k++) {
                    $headerOverride["headerProperty$k"] = $item->get("headerProperty$k") ?? 'name';
                    if ($headerOverride["headerProperty$k"] === 'custom') {
                        $headerOverride["headerText$k"] = $item->get("headerText$k");
                    }
                }

                foreach ($this->prepareConfiguratorItemDataForAttributes($feed, $attributesIds, $effectiveCode, $headerOverride) as $row) {
                    $attributeItem = $this->getEntityManager()->getRepository('ExportConfiguratorItem')->get();
                    $attributeItem->set($row);
                    $attributeItem->id = IdGenerator::unsortableId();
                    $attributeItem->set('entity', $entityName);
                    $attributeItem->skipLanguageRedirect = true;
                    $collection->append($attributeItem);
                }
            } else {
                $item->set('entity', $entityName);
                $collection->append($item);
            }
        }

        // put attributes to metadata
        $attributesIds = array_unique(array_filter(array_column($collection->toArray(), 'entityAttributeId')));
        if (!empty($attributesIds)) {
            $attributes = $this
                ->getEntityManager()
                ->getRepository('Attribute')
                ->getAttributesByIds(array_values($attributesIds));
            if (!empty($attributes)) {
                $localeId = $effectiveLocaleId ?? $feed->get('localeId');
                $language = self::getLocalizedLanguage($this->container, $localeId);

                $hadLocaleIdOverride = array_key_exists('localeId', $GLOBALS);
                $previousLocaleId    = $GLOBALS['localeId'] ?? null;
                $GLOBALS['localeId'] = $localeId;

                foreach ($attributes as $row) {
                    $this->putAttributeToMetadata($entityName, $language, $row);
                }

                if ($hadLocaleIdOverride) {
                    $GLOBALS['localeId'] = $previousLocaleId;
                } else {
                    unset($GLOBALS['localeId']);
                }
            }
        }

        return $collection;
    }

    protected function getAttributeFieldConverter(): AttributeFieldConverter
    {
        return $this->container->get(AttributeFieldConverter::class);
    }

    protected function getEventManager(): Manager
    {
        return $this->container->get('eventManager');
    }

    protected function getLanguage(): Language
    {
        return $this->container->get('language');
    }

    public static function getLocalizedLanguage(Container $container, $locale)
    {
        if (!isset(self::$languages[$locale])) {
            self::$languages[$locale] = new Language($container, $locale);
        }

        return self::$languages[$locale];
    }
}
