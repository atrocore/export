/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore UG (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('export:views/export-configurator-item/fields/name', 'views/fields/enum',
    Dep => Dep.extend({

        listTemplate: 'export:export-configurator-item/fields/name/list',

        setup() {
            let entity = this.model.get('entity');
            let fields = this.getFieldsList(entity);
            let sortedFields = Object.keys(fields).sort((v1, v2) => (this.translateField(v1, entity) || '').localeCompare(this.translateField(v2, entity)));

            this.params.options = [];
            this.translatedOptions = {};

            sortedFields.forEach(field => {
                this.params.options.push(field);
                this.translatedOptions[field] = this.translateField(field, entity);
            });

            // select first
            if (!this.model.get('name') && this.params.options[0] && this.model.get('type') !== 'allAttributes') {
                this.model.set('name', this.params.options[0]);
            }

            this.listenTo(this.model, 'change:type', () => {
                if (this.model.get('type') === 'Fixed value' || this.model.get('type') === 'script') {
                    this.model.set(this.name, null);
                }
                this.reRender();
            })


            Dep.prototype.setup.call(this);
        },

        data() {
            let data = Dep.prototype.data.call(this);

            if (this.mode === 'list') {
                data.bold = this.model.get('type') === 'allAttributes';
                data.extraInfo = this.getExtraInfo();
            }

            return data;
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            if (this.mode === 'list') {
                const $row = this.$el.closest('tr');
                if (this.model.get('isInvalid')) {
                    $row.css('background-color', '#fde8e8');
                } else {
                    $row.css('background-color', '');
                }
            }
        },

        getValueForDisplay() {
            let name = this.model.get('name');

            if (this.mode !== 'list') {
                return name;
            }

            if (this.model.get('isInvalid')) {
                if (this.model.get('entityAttributeId')) {
                    const systemName = (this.model.get('virtualFields') || {}).systemName || this.model.get('name');
                    return `${this.translate('notFoundAttribute', 'labels', 'ExportConfiguratorItem')} (${systemName})`;
                }
                return `${this.translate('notFoundField', 'labels', 'ExportConfiguratorItem')} (${this.model.get('name')})`;
            }

            if (this.model.get('type') === 'Field') {
                name = this.translateField(name, this.model.get('entity'));
            }

            if (this.model.get('type') === 'allAttributes') {
                name = this.translate('allAttributes', 'labels', 'ExportConfiguratorItem').replace('%s', this.model.get('allAttributesCount'));
            }

            if (this.model.get('type') === 'Fixed value') {
                name = this.translate('fixedValue', 'fields', 'ExportConfiguratorItem');
            }

            if (this.model.get('type') === 'script') {
                name = this.translate('script', 'fields', 'ExportConfiguratorItem');
            }

            return name;
        },

        getExtraInfo() {
            let extraInfo = '';
            let exportByTranslation = this.getExportByTranslation();
            if (exportByTranslation) {
                extraInfo += `${this.translate('fields', 'labels', 'ExportFeed')}: ${exportByTranslation}`;
                if (this.model.get('exportIntoSeparateColumns')) {
                    extraInfo += `<br>${this.translate('exportIntoSeparateColumns', 'fields', 'ExportConfiguratorItem')}`;
                }
                if (this.model.get('zip')) {
                    extraInfo += '<br> Zip'
                }
            }

            if (this.model.get('type') === 'allAttributes') {
                let allChannels = [];
                this.ajaxGetRequest('Channel', null, { async: false }).success(res => {
                    allChannels = res.list || [];
                });

                let res = [];
                (this.model.get('channels') || []).forEach(item => {
                    if (item === 'withoutChannel') {
                        res.push(this.translate('withoutChannel', 'labels', 'ExportConfiguratorItem'));
                    } else {
                        allChannels.forEach(channel => {
                            if (channel.id === item) {
                                res.push(channel.name);
                            }
                        })
                    }
                })
                extraInfo += this.translate('channels', 'fields', 'ExportConfiguratorItem') + ': ' + res.join(', ');

                if (this.model.get('selectedLanguageOnly')) {
                    extraInfo += `<br>${this.translate('selectedLanguageOnly', 'fields', 'ExportConfiguratorItem')}`;
                }
            }

            return extraInfo;
        },

        getExportByTranslation() {
            let translations = [];
            (this.model.get('exportBy') || []).forEach(field => {
                if (field === 'id') {
                    translations.push(this.translate('id', 'fields', 'Global'));
                } else {
                    let entity;
                    if (this.model.get('type') === 'Field') {
                        entity = this.getMetadata().get(['entityDefs', this.model.get('entity'), 'links', this.model.get('name'), 'entity']);

                        if (this.getMetadata().get(['entityDefs', this.model.get('entity'), 'fields', this.model.get('name'), 'type']) === 'measure') {
                            entity = 'Unit';
                        }

                        if (this.model.get('entityAttributeId') && this.model.get('fieldDefs')) {
                            let fieldDefs = this.model.get('fieldDefs');

                            entity = fieldDefs.entity || 'Attribute';
                        }

                        const subtypeFieldDefs = this.getSubtypeFieldDefs();
                        if (subtypeFieldDefs) {
                            entity = subtypeFieldDefs.type === 'measure' ? 'Unit' : subtypeFieldDefs.entity;
                        }
                    }

                    if (entity) {
                        let parts = field.split('.');

                        if (field.substring(field.length - 2) === 'Id') {
                            translations.push(this.translate(field.substring(0, field.length - 2), 'fields', entity) + ' ' + this.translate('id', 'fields', 'Global'));
                        } else if (field.substring(field.length - 4) === 'Name') {
                            translations.push(this.translate(field.substring(0, field.length - 4), 'fields', entity) + ' ' + this.translate('name', 'fields', 'Global'));
                        } else if (parts.length === 2) {
                            let linkEntity = this.getMetadata().get(['entityDefs', entity, 'links', parts[0], 'entity']);
                            if (linkEntity) {
                                translations.push(this.translate(parts[0], 'fields', entity) + ' ' + this.translate(parts[1], 'fields', linkEntity));
                            }
                        } else {
                            translations.push(this.translate(field, 'fields', entity));
                        }
                    }
                }
            });

            return translations.join(', ');
        },

        /**
         * A virtual field - a value a module gives a record on request - is not a field of the entity, it has its label
         * in its defs.
         */
        translateField(field, entity) {
            const virtualFieldDefs = this.getVirtualFieldDefs(field, entity);
            if (virtualFieldDefs) {
                return virtualFieldDefs.label || field;
            }

            return this.translate(field, 'fields', entity);
        },

        /**
         * The defs of the field of a subtype the item exports, named "<Subtype>_<field>", as the server gives them with
         * the names of the subtype and of its field. Null for any other field.
         */
        getSubtypeFieldDefs() {
            const fieldDefs = this.model.get('fieldDefs');
            if (!fieldDefs || !fieldDefs.subtype || fieldDefs.name !== this.model.get('name')) {
                return null;
            }

            return fieldDefs;
        },

        getVirtualFieldDefs(field, entity) {
            if (this.getMetadata().get(['entityDefs', entity, 'fields', field])) {
                return null;
            }

            return this.getMetadata().get(['scopes', entity, 'exportVirtualFields', field]) || null;
        },

        getFieldsList(entity) {
            let result = {
                id: {
                    type: "varchar"
                }
            };

            let notExportedType = [
                'linkParent',
                'currencyConverted',
                'attachmentMultiple'
            ];

            if (entity) {
                let fields = this.getMetadata().get(['entityDefs', entity, 'fields']) || [];
                Object.keys(fields).forEach(name => {
                    let field = fields[name];
                    if (!notExportedType.includes(field.type) && !field.disabled && !field.exportDisabled) {
                        result[name] = fields[name];
                    }
                });

                const virtualFields = this.getMetadata().get(['scopes', entity, 'exportVirtualFields']) || {};
                for (const name in virtualFields) {
                    if (!result[name]) {
                        result[name] = virtualFields[name];
                    }
                }

                // a field of a subtype is added by its own action, so only the one of the item is listed
                const subtypeFieldDefs = this.getSubtypeFieldDefs();
                if (subtypeFieldDefs) {
                    result[subtypeFieldDefs.name] = subtypeFieldDefs;
                }
            }

            return result;
        },

    })
);