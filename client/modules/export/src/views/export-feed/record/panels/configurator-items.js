/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore UG (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('export:views/export-feed/record/panels/configurator-items', 'views/record/panels/relationship',
    Dep => Dep.extend({

        setup() {
            this.defs.create = false;

            Dep.prototype.setup.call(this);

            if (this.getAcl().check('ExportFeed', 'edit')) {
                this.actionList = [
                    {
                        label: 'selectFields',
                        action: 'selectFields'
                    },
                    {
                        label: 'selectAttributes',
                        action: 'selectAttributes'
                    },
                    {
                        label: 'addAllAttributes',
                        action: 'addAllAttributes'
                    },
                    {
                        label: 'addSubtypeField',
                        action: 'addSubtypeFields'
                    },
                    ...this.getVirtualFieldsActionList(),
                    {
                        label: 'addFixed',
                        action: 'addFixed'
                    },
                    {
                        label: 'addScript',
                        action: 'addScript'
                    },
                    {
                        label: 'removeAllItems',
                        action: 'removeAllItems'
                    }
                ];
            }

            this.listenTo(this.model, 'change:entity', () => {
                this.prepareActionsVisibility();
            });

            this.listenTo(this.model, 'change:fileType', () => {
                this.reRender();
            });

            this.listenTo(this.model, 'sync after:save after:inlineEditSave', () => {
                if (!['csv', 'xlsx'].includes(this.model.get('fileType'))) {
                    return
                }

                const hash = this._layoutHash;
                this.setupListLayout();

                if (hash === this._layoutHash) {
                    return;
                }

                const cb = () => {
                    const listView = this.getView('list')
                    listView.listLayout = this.defs.layout
                    listView._internalLayout = null
                    listView.getInternalLayout(() => {
                        this.actionRefresh()
                    })
                }

                if (this.getView('list')) {
                    cb()
                } else {
                    this.once('after:render', () => {
                        cb()
                    })
                }
            });

            this.listenTo(this.collection, 'update', () => {
                this.collection.forEach(model => {
                    if (model.get('entityAttributeId') && model.get('fieldDefs')) {
                        this.getMetadata().data.entityDefs[model.get('entity')].fields[model.get('name')] = model.get('fieldDefs');
                        this.getLanguage().data[model.get('entity')].fields[model.get('name')] = model.get('fieldDefs').label;
                    }

                    // the views of the item take a field of a subtype, named "<Subtype>_<field>", as a field of the entity
                    const fieldDefs = model.get('fieldDefs');
                    if (fieldDefs && fieldDefs.subtype && fieldDefs.name === model.get('name')) {
                        this.getMetadata().data.entityDefs[model.get('entity')].fields[model.get('name')] = fieldDefs;
                    }
                })
            });
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            this.prepareActionsVisibility();

            if (this.panelVisible()) {
                this.$el.parent().show();
            } else {
                this.$el.parent().hide();
            }
        },

        setupListLayout() {
            const numberOfHeaders = this.model.get('numberOfHeaders') || 0;

            let layout = [];
            this.ajaxGetRequest('Layout/list', { entityName: 'ExportConfiguratorItem' }, { async: false }).success(res => {
                layout = res.layout || [];
            });

            layout = layout.filter(cell => !/^headerText\d+$/.test(cell.name));

            layout.unshift({
                widthPx: '40',
                align: 'center',
                notSortable: true,
                customLabel: '',
                name: 'draggableIcon',
                view: 'views/fields/draggable-list-icon'
            })

            for (let k = 1; k <= numberOfHeaders; k++) {
                layout.push({
                    name: 'headerText' + k,
                    customLabel: numberOfHeaders === 1 ? 'Header' : ('Header ' + k),
                });
            }

            this.defs.layout = layout;
            this._layoutHash = JSON.stringify({
                layout,
                localeId: numberOfHeaders > 0 ? this.model.get('localeId') : null
            });
        },

        panelVisible() {
            if (this.model.name === 'Sheet') {
                return true;
            }

            return !(this.model.get('hasMultipleSheets')) && ['csv', 'xlsx'].includes(this.model.get('fileType'));
        },

        /**
         * The items adding columns of virtual fields, as modules describe them for an entity in
         * clientDefs.<entity>.exportConfiguratorItemsActions. Only the items of the entity of the feed are shown.
         */
        getVirtualFieldsActionList() {
            const result = [];
            const clientDefs = this.getMetadata().get('clientDefs') || {};

            for (const entity in clientDefs) {
                const actions = clientDefs[entity].exportConfiguratorItemsActions || {};
                for (const key in actions) {
                    result.push({
                        label: actions[key].label,
                        action: 'addVirtualFields',
                        data: {
                            entity: entity,
                            key: key
                        }
                    });
                }
            }

            return result;
        },

        prepareActionsVisibility() {
            const $virtualFieldsActions = $('.action[data-action=addVirtualFields][data-panel=configuratorItems]');
            $virtualFieldsActions.parent().hide();
            $virtualFieldsActions.filter(`[data-entity="${this.model.get('entity')}"]`).parent().show();

            const $addSubtypeFields = $('.action[data-action=addSubtypeFields][data-panel=configuratorItems]');
            if (this.getMetadata().get(`scopes.${this.model.get('entity')}.hasSubtypeFields`)) {
                $addSubtypeFields.show();
            } else {
                $addSubtypeFields.hide();
            }

            const $selectAttributes = $('.action[data-action=selectAttributes][data-panel=configuratorItems]');
            const $addAllAttributes = $('.action[data-action=addAllAttributes][data-panel=configuratorItems]');

            if (this.getMetadata().get(`scopes.${this.model.get('entity')}.hasAttribute`)) {
                $selectAttributes.show();
                $addAllAttributes.show();
            } else {
                $selectAttributes.hide();
                $addAllAttributes.hide();
            }
        },

        /**
         * The items belong to the export feed or to the sheet. An export feed is shown via its subtype record.
         */
        getOwnerName() {
            return this.getMetadata().get(['scopes', this.model.name, 'supertypeId']) || this.model.name;
        },

        getOwnerId() {
            return this.model.id;
        },

        actionRemoveAllItems() {
            this.confirm(this.translate('removeAllItemsConfirmation', 'labels', 'ExportFeed'), () => {
                this.notify('Removing...');

                let postData = {
                    entityType: this.getOwnerName(),
                };

                this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/removeAllItems`, postData).then(response => {
                    this.notify('Removed', 'success');
                    this.refreshPanel();
                });
            });
        },

        actionSelectFields() {
            const isMultilang = this.getConfig().get('isMultilangActive');

            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-records', {
                scope: 'EntityField',
                multiple: true,
                createButton: false,
                massRelateEnabled: false,
                allowSelectAllResult: false,
                boolFilterList: [
                    "fieldsFilter",
                    "notLingual",
                    "exportable"
                ],
                boolFilterData: {
                    fieldsFilter: {
                        entityId: this.model.get('entity')
                    }
                },
                additionalButtons: isMultilang ? [
                    {
                        name: 'selectAllLanguages',
                        label: this.translate('selectAllLanguages', 'labels', 'ExportFeed'),
                        style: 'primary'
                    }
                ] : []
            }, dialog => {
                dialog.render();
                this.notify(false);

                const doAddFields = (models, allLanguages) => {
                    if (models.massRelate) {
                        models = dialog.collection.models;
                    }
                    const fields = models.map(m => m.get('code'));
                    this.notify('Saving...');
                    this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addFields`, {
                        fields,
                        entityName: this.getOwnerName(),
                        allLanguages
                    }).then(() => {
                        this.notify('Saved', 'success');
                        this.refreshPanel();
                    });
                };

                dialog.once('select', models => doAddFields(models, false));
                dialog.once('selectAllLanguages', models => doAddFields(models, true));
            });
        },

        actionAddFixed() {
            this.notify('Saving...');
            let postData = {
                entityName: this.getOwnerName(),
            };
            this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addFixed`, postData).then(() => {
                this.notify('Saved', 'success');
                this.refreshPanel();
            });
        },

        actionAddScript() {
            this.notify('Saving...');
            let postData = {
                entityName: this.getOwnerName(),
            };
            this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addScript`, postData).then(() => {
                this.notify('Saved', 'success');
                this.refreshPanel();
            });
        },

        actionSelectAttributes() {
            const scope = 'Attribute';
            const viewName = this.getMetadata().get(['clientDefs', scope, 'modalViews', 'select']) || 'views/modals/select-records';
            const isMultilang = this.getConfig().get('isMultilangActive');

            this.notify('Loading...');
            this.createView('dialog', viewName, {
                scope: scope,
                multiple: true,
                createButton: false,
                massRelateEnabled: true,
                boolFilterList: ['onlyForEntity'],
                boolFilterData: {
                    onlyForEntity: this.model.get('entity')
                },
                allowSelectAllResult: false,
                additionalButtons: isMultilang ? [
                    {
                        name: 'selectAllLanguages',
                        label: this.translate('selectAllLanguages', 'labels', 'ExportFeed'),
                        style: 'primary'
                    }
                ] : []
            }, dialog => {
                dialog.render();
                this.notify(false);

                const doAddAttributes = (models, allLanguages) => {
                    if (models.massRelate) {
                        models = dialog.collection.models;
                    }
                    const attributesIds = models.map(m => m.get('id'));
                    this.notify('Saving...');
                    this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addAttributes`, {
                        attributesIds,
                        entityName: this.getOwnerName(),
                        allLanguages
                    }).then(() => {
                        this.notify('Saved', 'success');
                        this.refreshPanel();
                    });
                };

                dialog.once('select', models => doAddAttributes(models, false));
                dialog.once('selectAllLanguages', models => doAddAttributes(models, true));
            });
        },

        actionAddVirtualFields(data) {
            const defs = this.getMetadata().get(['clientDefs', data.entity, 'exportConfiguratorItemsActions', data.key]);
            if (!defs || data.entity !== this.model.get('entity')) {
                return;
            }

            this.notify('Loading...');
            this.createView('dialog', defs.view, {
                entityName: data.entity
            }, this.onVirtualFieldsDialogCreated.bind(this));
        },

        /**
         * The fields of the subtypes are added the same way as the virtual fields, each named "<Subtype>_<field>".
         */
        actionAddSubtypeFields() {
            const entity = this.model.get('entity');
            if (!this.getMetadata().get(`scopes.${entity}.hasSubtypeFields`)) {
                return;
            }

            this.notify('Loading...');
            this.createView('dialog', 'views/modals/select-subtype-field', {
                entityName: entity,
                multiple: true,
                boolFilterList: ['exportable']
            }, this.onVirtualFieldsDialogCreated.bind(this));
        },

        onVirtualFieldsDialogCreated(dialog) {
            dialog.render();
            this.notify(false);
            dialog.once('add', this.addVirtualFields, this);
            // the dialog stays a child of the panel until cleared, so it would be shown again on each render of the panel
            dialog.once('add close', this.clearDialog, this);
        },

        clearDialog() {
            this.clearView('dialog');
        },

        /**
         * The dialog gives the items selected, each named after a virtual field.
         */
        addVirtualFields(items) {
            const fields = [];
            for (const item of items) {
                fields.push(item.name);
            }

            if (!fields.length) {
                return;
            }

            this.notify('Saving...');
            this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addVirtualFields`, {
                fields: fields,
                entityName: this.getOwnerName()
            }).success(this.onVirtualFieldsAdded.bind(this));
        },

        onVirtualFieldsAdded() {
            this.notify('Saved', 'success');
            this.refreshPanel();
        },

        actionAddAllAttributes() {
            this.notify('Saving...');
            this.ajaxPostRequest(`ExportFeed/${this.getOwnerId()}/addAllAttributes`, {
                entityName: this.getOwnerName()
            }).success(() => {
                this.notify('Saved', 'success');
                this.refreshPanel();
            }).error(() => {
                this.notify('Error occurred', 'error');
            });
        },

        refreshPanel() {
            $('.action[data-action=refresh][data-panel=configuratorItems]').click();
        },

    })
);