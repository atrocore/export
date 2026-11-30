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

namespace Export\DataConvertor;

use Atro\Core\EventManager\Manager;
use Atro\Core\KeyValueStorages\StorageInterface;
use Atro\Core\Container;
use Atro\Core\Utils\Config;
use Atro\Core\Utils\Language;
use Atro\Core\Utils\Metadata;
use Espo\ORM\EntityManager;
use Export\FieldConverters\AbstractType;
use Export\Services\ExportFeed;
use Atro\Core\Services\AbstractRecordService;

class Convertor
{
    protected Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    public function convert(array $record, array $configuration): array
    {
        if ($configuration['type'] == 'Fixed value') {
            if (isset($configuration['fixedValue'])) {
                return [$configuration['column'] => (string)$configuration['fixedValue']];
            }
            return [$configuration['column'] => ""];
        }

        return $this->convertType($this->getConfigurationItemType($configuration), $record, $configuration);
    }

    public function createFieldConverter(string $type): AbstractType
    {
        $fieldConverterClass = '\Export\FieldConverters\\' . ucfirst($type) . 'Type';
        if (!class_exists($fieldConverterClass) || !is_a($fieldConverterClass, AbstractType::class, true)) {
            $fieldConverterClass = '\Export\FieldConverters\VarcharType';
        }

        return new $fieldConverterClass($this);
    }

    public function convertType(string $type, array $record, array $configuration): array
    {
        $result = [];

        if ($configuration['type'] === 'script') {
            $template = $configuration['script'] ?? '';
            $templateData = [
                'record'        => $record,
                'configuration' => $configuration
            ];
            $result[$configuration['column']] = $this->container->get('twig')
                ->renderTemplate((string)$template, $templateData);
            return $result;
        }

        $fieldConverterClass = '\Export\FieldConverters\\' . ucfirst($type) . 'Type';
        if (!class_exists($fieldConverterClass) || !is_a($fieldConverterClass,
                \Export\FieldConverters\AbstractType::class, true)) {
            $fieldConverterClass = '\Export\FieldConverters\VarcharType';
        }

        $this->getMemoryStorage()->set('configurationItemData', $configuration);

        $fieldConverter = new $fieldConverterClass($this);

        $subtypeFieldDefs = empty($configuration['entityAttributeId']) && !empty($configuration['entity']) && !empty($configuration['field'])
            ? $this->getSubtypeFieldDefs($configuration['entity'], (string)$configuration['field'])
            : null;

        if (!empty($configuration['entityAttributeId']) && !empty($record['_entity']) && empty($record['_entity']->hasAttributeValue($configuration['field']))) {
            $result[$configuration['column']] = $configuration['markForUnlinkedAttribute'];
        } elseif ($subtypeFieldDefs !== null && !$this->isRecordOfSubtype($record, $subtypeFieldDefs['subtype'])) {
            // a record of another subtype has no such field
            $result[$configuration['column']] = $configuration['nullValue'];
        } else {
            $fieldConverter->convertToString($result, $record, $configuration);
        }

        return $result;
    }

    public function getEntity(string $scope, string $id)
    {
        return $this->getService($scope)->getEntity($id);
    }

    public function getMemoryStorage(): StorageInterface
    {
        return $this->container->get('memoryStorage');
    }

    public function getMetadata(): Metadata
    {
        return $this->container->get('metadata');
    }

    public function getConfig(): Config
    {
        return $this->container->get('config');
    }

    public function getService(string $serviceName): AbstractRecordService
    {
        return $this->container->get('serviceFactory')->create($serviceName);
    }

    public function getEntityManager(): EntityManager
    {
        return $this->container->get('entityManager');
    }

    public function getEventManager(): Manager
    {
        return $this->container->get('eventManager');
    }

    public function translate(string $key, string $tab, string $scope): string
    {
        /** @var Language $language */
        $language = $this->container->get('language');
        return $language->translate($key, $tab, $scope);
    }

    public function getLocalizedLanguage(string $locale): Language
    {
        return ExportFeed::getLocalizedLanguage($this->container, $locale);
    }

    public function getConfigurationItemType(array $configuration): string
    {
        return $this->getTypeForField($configuration['entity'], $configuration['field'] ?? null);
    }

    public function getTypeForField(string $entityName, ?string $field): string
    {
        if ($field === null) {
            return 'varchar';
        }

        $fieldDefs = $this->getFieldDefs($entityName, $field);
        $type = $fieldDefs['type'] ?? 'varchar';

        if ($type === 'link' && !empty($fieldDefs['entity']) && $fieldDefs['entity'] === 'Unit') {
            $type = 'unit';
        }

        if($type === 'script') {
            $type = $fieldDefs['outputType'] ?? 'text';
        }

        return $type;
    }

    /**
     * The defs of a field of the entity, of a virtual field a module describes for the export, or of a field of a
     * subtype exported on its supertype under the name "<Subtype>_<field>".
     */
    public function getFieldDefs(string $entityName, string $field): ?array
    {
        // a virtual field is not a field of the entity, a module describes it for the export
        return $this->getMetadata()->get(['entityDefs', $entityName, 'fields', $field])
            ?? $this->getMetadata()->get(['scopes', $entityName, 'exportVirtualFields', $field])
            ?? $this->getSubtypeFieldDefs($entityName, $field);
    }

    /**
     * The defs of a field of a subtype exported on its supertype under the name "<Subtype>_<field>", null for any other
     * field.
     */
    public function getSubtypeFieldDefs(string $entityName, string $field): ?array
    {
        $key = "exportSubtypeFieldDefs_{$entityName}_{$field}";
        if (!$this->getMemoryStorage()->has($key)) {
            $this->getMemoryStorage()->set($key, $this->getService('ExportConfiguratorItem')->getSubtypeFieldDefs($entityName, $field) ?? false);
        }

        return $this->getMemoryStorage()->get($key) ?: null;
    }

    /**
     * Whether the record is of the subtype: the values of the fields of the subtype come in the meta of the records of
     * the subtype only.
     */
    protected function isRecordOfSubtype(array $record, string $subtype): bool
    {
        if (empty($record['_entity'])) {
            return false;
        }

        $prefix = $subtype . '_';
        foreach ($record['_entity']->get('_meta')['subtypeFields'] ?? [] as $name => $value) {
            if (str_starts_with((string)$name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
