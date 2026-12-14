/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore UG (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

Espo.define('export:views/export-configurator-item/fields/header-text', 'views/fields/varchar', function (Dep) {

    const attributeCache = {};

    return Dep.extend({
        init: function () {
            Dep.prototype.init.call(this);

            this.prepareValue();
            this.listenTo(this.model, 'change:name change:' + this.getHeaderPropertyFieldName() + ' change:exportIntoSeparateColumns', () => {
                this.prepareValue();
                this.reRender();
            });
        },

        getHeaderPropertyFieldName() {
            return 'headerProperty' + this.name.substring('headerText'.length);
        },

        afterRender() {
            Dep.prototype.afterRender.call(this);

            if (this.mode === 'list') {
                this.setReadOnly();
            }
        },

        prepareValue() {
            if (this.mode !== 'list') {
                if (this.model.get('type') === 'Field') {
                    this.prepareFieldValue();
                }
            }
        },

        prepareFieldValue() {
            const headerProperty = this.model.get(this.getHeaderPropertyFieldName());

            if (headerProperty === 'custom') {
                this.prepareCustomValue();
                return;
            }

            if (this.model.get('entityAttributeId')) {
                this.prepareAttributeValue(headerProperty);
                return;
            }

            const virtualFieldDefs = this.getVirtualFieldDefs();
            if (virtualFieldDefs && headerProperty === 'name') {
                this.model.set(this.name, virtualFieldDefs.label || this.model.get('name'));
                return;
            }

            if (headerProperty === 'code') {
                this.model.set(this.name, this.model.get('name'));
                return;
            }

            if (headerProperty === 'name' || headerProperty === 'tooltipText' || this.model.isNew()) {
                this.prepareTranslatedFieldValue(headerProperty === 'tooltipText' ? 'tooltips' : 'fields');
                return;
            }

            if (headerProperty) {
                this.prepareEntityFieldPropertyValue(headerProperty);
            }
        },

        getSubtypeFieldDefs() {
            const fieldDefs = this.model.get('fieldDefs');
            if (!fieldDefs || !fieldDefs.subtype || fieldDefs.name !== this.model.get('name')) {
                return null;
            }

            return fieldDefs;
        },

        getVirtualFieldDefs() {
            const entity = this.model.get('entity');
            const field = this.model.get('name');
            if (!field || this.getMetadata().get(['entityDefs', entity, 'fields', field])) {
                return null;
            }

            return this.getMetadata().get(['scopes', entity, 'exportVirtualFields', field]) || null;
        },

        prepareCustomValue() {
            const value = this.model.get('data')?.[this.name];
            if (value) {
                this.model.set(this.name, value);
            }
        },

        getExportFeedLocaleId() {
            if (this.model.get('exportFeedData')) {
                return this.model.get('exportFeedData').localeId;
            }

            let localeId = null;
            const exportFeedId = this.model.get('_entityFrom').exportFeedId;
            this.ajaxGetRequest(`ExportFeed/${exportFeedId}`, {}, { async: false }).success(res => {
                localeId = res.localeId;
            })

            return localeId;
        },

        getLocalizedFieldName(localeId, scope, fieldName) {
            if (!localeId || !this.getMetadata().get(`entityDefs.${scope}.fields.${fieldName}.isMultilang`)) {
                return fieldName;
            }

            let languageCode = null;
            $.each(this.getConfig().get('referenceData')?.Locale ?? {}, (key, locale) => {
                if (locale.id === localeId) {
                    languageCode = locale.languageCode;
                }
            });

            if (!languageCode) {
                return fieldName;
            }

            const mainLanguage = this.getConfig().get('mainLanguage') || '';
            if (languageCode.toLowerCase() === mainLanguage.toLowerCase()) {
                return fieldName;
            }

            const inputLanguageList = this.getConfig().get('inputLanguageList') || [];
            if (!inputLanguageList.includes(languageCode)) {
                return fieldName;
            }

            const suffix = languageCode.toLowerCase().split('_').map(part => part.charAt(0).toUpperCase() + part.slice(1)).join('');

            return fieldName + suffix;
        },

        getAttribute(attributeId) {
            if (!attributeCache[attributeId]) {
                Espo.Ajax.getRequest(`Attribute/${attributeId}`, {}, {async: false, metaContext: 'subtype'}).then(res => {
                    attributeCache[attributeId] = (res._meta && res._meta.subtype && res._meta.subtype.data) || res;
                });
            }

            return attributeCache[attributeId];
        },

        getLocalizedRelatedValue(entityType, id, fieldName, localeId) {
            const localizedFieldName = this.getLocalizedFieldName(localeId, entityType, fieldName);

            let value = null;
            this.ajaxGetRequest(`${entityType}/${id}`, {}, { async: false }).success(res => {
                value = res[localizedFieldName] || res[fieldName];
            });

            return value;
        },

        prepareTranslatedFieldValue(category) {
            let originField = this.model.get('name');
            const localeId = this.getExportFeedLocaleId();

            this.getTranslates(localeId, translates => {
                let columnName = originField;
                if (translates[this.model.get('entity')] && translates[this.model.get('entity')][category] && translates[this.model.get('entity')][category][originField]) {
                    columnName = translates[this.model.get('entity')][category][originField];
                } else if (translates['Global'] && translates['Global'][category] && translates['Global'][category][originField]) {
                    columnName = translates['Global'][category][originField];
                }
                this.model.set(this.name, columnName);
            });
        },

        prepareEntityFieldPropertyValue(headerProperty) {
            const subtypeFieldDefs = this.getSubtypeFieldDefs();
            const entityType = subtypeFieldDefs ? subtypeFieldDefs.subtype : this.model.get('entity');
            const fieldName = subtypeFieldDefs ? subtypeFieldDefs.subtypeField : this.model.get('name');

            const value = headerProperty === 'foreignCode'
                ? this.getMetadata().get(`entityDefs.${entityType}.links.${fieldName}.foreign`)
                : this.getMetadata().get(`entityDefs.${entityType}.fields.${fieldName}.${headerProperty}`);

            this.model.set(this.name, value || '');
        },

        prepareAttributeValue(headerProperty) {
            if (!headerProperty) {
                return;
            }

            if (headerProperty === 'name' && this.model.get('fieldDefs')) {
                this.model.set(this.name, this.model.get('fieldDefs').label);
                return;
            }

            const attributeId = this.model.get('entityAttributeId');
            const propertyType = this.getMetadata().get(`entityDefs.Attribute.fields.${headerProperty}.type`);
            const localeId = this.getExportFeedLocaleId();

            const res = this.getAttribute(attributeId);
            if (!res) {
                return;
            }

            let value = res[headerProperty];

            if (propertyType === 'link') {
                const relatedEntityType = this.getMetadata().get(`entityDefs.Attribute.links.${headerProperty}.entity`)
                    || this.getMetadata().get(`entityDefs.Attribute.fields.${headerProperty}.entity`);
                const relatedId = res[headerProperty + 'Id'];

                value = relatedId && relatedEntityType
                    ? this.getLocalizedRelatedValue(relatedEntityType, relatedId, 'name', localeId)
                    : null;
                if (!value) {
                    value = res[headerProperty + 'Name'];
                }
            } else if (propertyType === 'linkMultiple') {
                value = Object.values(res[headerProperty + 'Names'] || {}).join(', ');
            } else {
                const localizedField = this.getLocalizedFieldName(localeId, 'Attribute', headerProperty);
                value = res[localizedField] || res[headerProperty];
            }

            this.model.set(this.name, value || '');
        },

        getTranslates(locale, callback) {
            this.ajaxGetRequest(`i18n`, { locale: locale }).then(responseData => {
                callback(responseData);
            });
        },

    })
});
