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
use Atro\MetadataSources\DynamicActions;
use Export\MetadataSources\MaxNumberOfHeaders;

final class AddExportHeaderAndResponseFields implements MetadataPassInterface
{
    private CompilationContext $context;

    public static function getLoadOrder(): int
    {
        return 5139;
    }

    public function process(array &$metadata, CompilationContext $context): void
    {
        $this->context = $context;

        if (isset($metadata['entityDefs']['Attribute'])) {
            $metadata['entityDefs']['ExportConfiguratorItem']['fields']['entityAttribute'] = [
                'type' => 'link'
            ];
            $metadata['entityDefs']['ExportConfiguratorItem']['links']['entityAttribute'] = [
                'type'   => 'belongsTo',
                'entity' => 'Attribute'
            ];
        }

        if (!empty($metadata['entityDefs']['ImportFeed'])) {
            $metadata['entityDefs']['ExportFeedTypeHttp']['fields']['processResponse'] = [
                'type' => 'link',
            ];
            $metadata['entityDefs']['ExportFeedTypeHttp']['links']['processResponse'] = [
                'type'   => 'belongsTo',
                'entity' => 'ImportFeed',
            ];
            $metadata['entityDefs']['ExportFeedTypeHttp']['fields']['processResponseFormatter'] = [
                'type'                  => 'text',
                'view'                  => 'views/fields/script',
                'conditionalProperties' => [
                    'visible' => [
                        'conditionGroup' => [
                            [
                                'type'      => 'isNotEmpty',
                                'attribute' => 'processResponseId',
                            ],
                        ],
                    ],
                ],
            ];
        }

        foreach ($this->getDynamicActions() as $action) {
            if ($action['type'] === 'export' && !empty($action['source_entity']) && !empty($action['usage'])) {
                $params = [
                    'acl' => [
                        'scope'  => 'ExportFeed',
                        'action' => 'read',
                    ]
                ];

                $defsKey = "dynamic" . ucfirst($action['usage']) . "Actions";

                foreach ($metadata['clientDefs'][$action['source_entity']][$defsKey] ?? [] as $key => $recordAction) {
                    if ($recordAction['id'] === $action['id']) {
                        $metadata['clientDefs'][$action['source_entity']][$defsKey][$key] = array_merge($recordAction, $params);
                        break;
                    }
                }
            }
        }

        $this->prepareHeaderFields($metadata);
    }

    private function prepareHeaderFields(array &$data): void
    {
        $max = $this->computeMaxNumberOfHeaders();

        $data['scopes']['ExportFeed']['maxNumberOfHeaders'] = $max;

        $options = $this->computeHeaderPropertyOptions($data);

        for ($k = 1; $k <= $max; $k++) {
            $visible = [
                'conditionGroup' => [
                    ['type' => 'greaterThanOrEquals', 'attribute' => 'exportFeedNumberOfHeaders', 'value' => $k],
                ],
            ];

            $data['entityDefs']['ExportConfiguratorItem']['fields']["headerText$k"] = [
                'type'                  => 'varchar',
                'notStorable'           => true,
                'dataField'             => true,
                'tooltip'               => true,
                'view'                  => 'export:views/export-configurator-item/fields/header-text',
                'conditionalProperties' => [
                    'visible'  => [
                        'conditionGroup' => array_merge($visible['conditionGroup'], [
                            ['type' => 'notEquals', 'attribute' => 'type', 'value' => 'allAttributes'],
                        ]),
                    ],
                    'readOnly' => [
                        'conditionGroup' => [
                            ['type' => 'notEquals', 'attribute' => "headerProperty$k", 'value' => 'custom'],
                        ],
                    ],
                ],
            ];

            $data['entityDefs']['ExportConfiguratorItem']['fields']["headerProperty$k"] = [
                'type'                  => 'enum',
                'required'              => true,
                'notStorable'           => true,
                'dataField'             => true,
                'view'                  => 'export:views/export-configurator-item/fields/header-property',
                'options'               => $options,
                'default'               => 'custom',
                'conditionalProperties' => ['visible' => $visible],
            ];
        }
    }

    private function computeHeaderPropertyOptions(array $data): array
    {
        $options = ['id','custom', 'name', 'code', 'tooltipText'];

        $attributePropertyTypes = ['varchar', 'text', 'enum', 'link', 'linkMultiple'];
        foreach ($data['entityDefs']['Attribute']['fields'] ?? [] as $field => $defs) {
            if (empty($defs['notStorable']) && in_array($defs['type'] ?? null, $attributePropertyTypes, true)) {
                $options[] = $field;
            }
        }

        return array_values(array_unique($options));
    }

    private function getDynamicActions(): array
    {
        if (!$this->context->getConfig('isInstalled', false)) {
            return [];
        }

        return $this->context->getSource(DynamicActions::class);
    }

    private function computeMaxNumberOfHeaders(): int
    {
        return $this->context->getSource(MaxNumberOfHeaders::class)['max'];
    }
}
