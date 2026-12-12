// Control Panel entry point. Components, fieldtypes and Inertia pages register inside the
// booting callback so they run once Statamic has initialized.
import SchemaTemplatesIndex from './pages/SchemaTemplates/Index.vue'
import SchemaTemplatesSectionDefaultsIndex from './pages/SchemaTemplates/SectionDefaults/Index.vue'
import SchemaTemplatesBlueprintDefaultsIndex from './pages/SchemaTemplates/BlueprintDefaults/Index.vue'
import SchemaTemplatesJsonLdCache from './pages/SchemaTemplates/JsonLdCache.vue'
import SchemaObjectFieldtype from './components/fieldtypes/SchemaObjectFieldtype.vue'
import SchemaTypeFieldtype from './components/fieldtypes/SchemaTypeFieldtype.vue'

Statamic.booting(() => {
    Statamic.$components.register('schema_object-fieldtype', SchemaObjectFieldtype)
    Statamic.$components.register('schema_type-fieldtype', SchemaTypeFieldtype)
    Statamic.$inertia.register('aether-schema::SchemaTemplatesIndex', SchemaTemplatesIndex)
    Statamic.$inertia.register('aether-schema::SchemaTemplatesSectionDefaultsIndex', SchemaTemplatesSectionDefaultsIndex)
    Statamic.$inertia.register('aether-schema::SchemaTemplatesBlueprintDefaultsIndex', SchemaTemplatesBlueprintDefaultsIndex)
    Statamic.$inertia.register('aether-schema::SchemaTemplatesJsonLdCache', SchemaTemplatesJsonLdCache)
})
