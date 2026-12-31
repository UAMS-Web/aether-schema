The settings the add-on reads and the Antlers tags it provides.

## Configuration

Publish the file with `php artisan vendor:publish --tag=aether-schema-config`, then set keys in `config/aether-schema.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `audio_series_taxonomy` | A taxonomy handle | `audio_series` | The taxonomy that holds audio and podcast series. An entry's `series` field is read as a series only when it targets this taxonomy. An empty or non-string value falls back to the default. |
| `multisite_settings_global_set` | A global set handle | `uams_multisite_settings` | The global set whose `schema_subject` and `schema_website` fields override the site defaults. An empty or non-string value falls back to the default. |
| `schema_objects_collection` | A collection handle | `schema_objects` | The collection whose entries are the schema templates. An empty or non-string value falls back to the default. |
| `subject_matter_collection` | A collection handle | `subject_matter` | The collection of subject matter entries. They have no route, so their `@id` is built from the path `/subject-matter/{slug}`. An empty or non-string value falls back to the default. |
| `clinical_specializations_collection` | A collection handle | `clinical_specializations` | The collection of clinical specialization entries, whose `@id` is built from `/clinical-specializations/{slug}`. An empty or non-string value falls back to the default. |
| `geographic_locations_taxonomy` | A taxonomy handle | `geographic_locations` | The taxonomy `schema_thing_refs` reads terms from when the call names none. An empty or non-string value falls back to the default. |

## Schema template settings

The add-on merges its own `schema_templates` settings under the host's `config/schema_templates.php`. A host value wins. `json_ld_cache` is merged one level down, so a host that sets one of its keys keeps the others. Anything nested deeper, such as `warm` or a list, is replaced whole. To publish the file:

```bash
php artisan vendor:publish --tag=aether-schema-templates-config
```

| Key | Default | What it sets |
| --- | --- | --- |
| `json_ld_compose_profile.enabled`, `.top_n` | `false`, `10` | Compose-time profiling and how many samples a request keeps. |
| `json_ld_cache.enabled` | `true` | The master switch for the JSON-LD caches. |
| `json_ld_cache.output_enabled` | `true` | The per-page output cache. |
| `json_ld_cache.fragments_enabled` | `true` | The cache of nodes shared between pages. |
| `json_ld_cache.ttl_seconds` | `3600` | How long a cached payload lasts. |
| `json_ld_cache.rebuild_lock_seconds` | `300` | How long one request may hold the rebuild lock. |
| `json_ld_cache.bust_cache_key`, `.clear_epoch_cache_key`, `.last_bump_meta_key`, `.last_warm_meta_key` | `schema_templates:json_ld:...` | The cache keys behind invalidation and the Control Panel summary. |
| `json_ld_cache.invalidate_entry_collections`, `.invalidate_global_set_handles`, `.invalidate_taxonomies` | `[]` | The handles whose saves invalidate the cache. |
| `json_ld_cache.warm.*` | empty lists, `pages`, `/` | What cache warming requests. |

Site defaults are read from `resources/addons/schema-templates.yaml`. Section and blueprint defaults are read from the `inject.schema_templates` block of the collection or taxonomy.

## Control Panel screens

Schema Templates, under Tools, edits the defaults cascade and works the JSON-LD cache. The navigation entry shows for a user who holds any of these permissions, in the Schema Templates group, and each screen needs its own.

| Screen | Permission | What it does |
| --- | --- | --- |
| Site Defaults | `edit schema site defaults` | Turns schema output on or off and picks the subject, website, webpage and main content templates for the selected site. |
| Section Defaults | `edit schema section defaults` | Does the same for a collection or taxonomy, for webpage and main content. |
| Blueprint Defaults | `edit schema blueprint defaults` | Does the same for one blueprint of a collection or taxonomy. |
| JSON-LD cache | `manage schema json ld cache` | Shows the cache state, and clears or warms it. |

The pickers list the entries of the collection named by `schema_object.entries_collection`, or else `aether-schema.schema_objects_collection`.

## Fieldtypes and blueprint

| Fieldtype | What it stores |
| --- | --- |
| `schema_object` | A Schema.org object: its type, and the properties filled in for it. |
| `schema_type` | One or more Schema.org types or enumeration members, picked by drilling down from starting types (`mode: chained`) or from a searchable list (`mode: single`). |
| `schema_template_entries` | Entry ids, as `entries` does. With no `collections` of its own it picks from the schema template collection. The blueprint editor does not offer it. |

The Control Panel assets are built and published with the add-on. A site that compiles the add-on's sources itself defines the Vite alias `@aether-fieldtypes` as `vendor/uams-web/aether-fieldtypes/resources/js`.

The `schema_object` editor loads its property fields from the Control Panel route `POST schema-object/replicator-data`.

The add-on serves the `schema_object` blueprint as the `schema_objects` collection's own, or that of the collection named by `aether-schema.schema_objects_collection`. It replaces the host's `resources/blueprints/collections/schema_objects/` directory: move any change made there, and any other blueprint of the collection, to `resources/blueprints/vendor/collections/schema_objects/`, then delete the directory. Saving the blueprint in the Control Panel writes an override to the same place, which wins. An override whose `inherit_from` field has `type: entries` and names `schema_objects` keeps that collection; on a site with another handle, give the field `type: schema_template_entries` and no `collections`.

A dotted handle looks only in the host's blueprint directory, so code uses `Blueprint::in('collections/schema_objects')` or `Blueprint::find('collections.schema_objects::schema_object')`. Because the blueprint comes from an added directory, the Control Panel also lists it in a separate group of additional blueprints and does not delete it.

Resolving a blueprint served this way needs the `statamic-blueprint-namespace-slash.patch` of [`UAMS-Web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms) applied to the host's `statamic/cms`. Without it, listing the collection's blueprints or loading one of its entries' blueprints fails with "Undefined array key 0".

The property picker for a referenced entry also names a query scope, `entries_by_schema_type_*`, and a validation rule, `entry_schema_type_in`. The add-on supplies both through `uams-web/aether-enums`, which it installs, so a host registers neither. A host's own scope or rule of the same name wins.

The add-on merges its `schema_object` settings under the host's `config/schema_object.php`, one key at a time: a key the host sets replaces the add-on's value whole. To publish the file:

```bash
php artisan vendor:publish --tag=aether-schema-object-config
```

| Key | Default | What it sets |
| --- | --- | --- |
| `slot_type_roots` | `Person` and `Organization`, `WebSite`, `WebPage`, any | The root types offered for the subject, website, webpage and main content slots. |
| `entries_collection` | unset | The collection whose entries a property can reference. Unset, it is the collection named by `aether-schema.schema_objects_collection`. |
| `property_blacklist.general` | A list of property names | Properties hidden in the editor for every type. |
| `property_blacklist.specific` | Lists keyed by type | Properties hidden in the editor for one type. |

## JSON-LD cache

Saving an entry, a global set, a global set's values or a term marks the output cache stale, so each page is built again, when its collection, global set or taxonomy is listed under `json_ld_cache.invalidate_entry_collections`, `.invalidate_global_set_handles` or `.invalidate_taxonomies`.

A page that was served without current JSON-LD is kept out of Statamic's static cache. The add-on adds the middleware that does this to the `statamic.web` group.

| Command | What it does |
| --- | --- |
| `schema-templates:clear-json-ld-cache` | Clears the output cache, previous copies included. |
| `schema-templates:warm-json-ld-cache` | Requests each site's homepage and the pages the `json_ld_cache.warm` settings lead to, so their JSON-LD is built. `--site=` limits it to one site. An entry that redirects is not requested. |

For a homepage in the site tree, the command checks the linked entry's publication status, collection, and redirect settings. If the site's address ends in `/health/` and the homepage entry points to `/health`, the command requests both paths. Statamic can cache each path separately.

Warming treats an entry of the host's `people.collection` collection, `people` when that is not set, as a person.

## Tags

| Tag | Parameters | Output |
| --- | --- | --- |
| `schema_ld_json` | `subject`, `website`, `webpage`, `main_content`: each a schema template entry id that overrides the cascade for that slot. Optional: `page_url`, `main_content_type`, described below | The `<script type="application/ld+json">` block for the current entry or term, or nothing when schema output is off for it. |
| `schema_template_node` | `id`: one or more template entry ids, such as `a\|b`. Optional: `instance_index`, `enabled`, `type_override` | The JSON-LD node or nodes built from those templates, or a `{"@id": ...}` reference to a node already in the graph. |
| `get_schema_slot` | `slot`: `subject`, `website`, `webpage` or `main_content`, also written `get_schema_slot:subject`. Optional: `full_id` | `#` followed by the entry id of the slot, or the full `@id` with `full_id="true"`. |
| `schema_country` | `code`: one ISO 3166-1 code or an array of codes. Optional: `code_type`, `alpha2` by default | A schema.org `Country` object, or an array of them. Unknown codes are skipped. |
| `schema_thing_from_relationship` | `mode`: `direct` (default), `secondary`, `tertiary` or `global`; `current_field`, `secondary_field`, `tertiary_field` and the other traversal, scope and limit parameters listed below; `schema_object`: the template entry id | A JSON array of nodes, one for each entry, term, asset or global set the field path reaches, each built from the template. |
| `schema_thing_refs` | `field`; `mode`: `terms` (default), `entries`, `linked_entries` or `global`; `taxonomy`, `term_entries_field`, `term_limit`, `linked_entries_field`, `linked_limit`, `entry_limit`, `global`, `site` | A JSON array of `{"@id": ...}` references to schema template entries. |
| `schema_subject_matter_keywords` | The field, scope and limit parameters of `schema_thing_from_relationship`. `mode` is `direct`, `secondary` or `tertiary`, and any other value reads as `direct`. `schema_object`, `merge_source_context` and `direct_term_data_equals_*` are not applied | A JSON array of keyword strings: the titles, alternate names and `same_as` URLs of what the same path reaches. |
| `schema_amenity_features` | `hearing_loop`, `auracast`, `wheelchair_entrance`, `wheelchair_parking`, `wheelchair_restroom`: each the bound value of a Yes, No or Not applicable toggle | A JSON array of `LocationFeatureSpecification` nodes with a Boolean `value`, one for each toggle answered Yes or No. Nothing when none is. |
| `schema_geo_coordinates` | `coordinate`: a `lat` and `lng` pair from a GPS field. Optional: `latitude`, `longitude`, `elevation`, which override it | A `GeoCoordinates` object with numeric latitude and longitude. Nothing unless both resolve. |
| `schema_language` | `codes`: a comma-separated string or a bound array. Optional: `standard` (`bcp47` by default, or `iso639`), `delimiter` | A `Language` object or an array of them. A code with no matching language is output as plain text. |
| `schema_languages` | `languages`: the bound value of a multi-select language field | An array of `Language` nodes, one for each selected language, with the label as `name` and the code as `alternateName`. |
| `schema_location_contact_points` | `phone_appointment_new`, `phone_appointment_return`, `ac_enabled`, `ac_primary`, `ac_specialty`, their `_fallback` forms, `phone_additional`. Optional: `appointment_enabled`, the toggle for a separate appointment number. When it is given and is not on, the new and return appointment numbers are left out; when it is absent, they are read | An array of `ContactPoint` nodes for the appointment numbers and the additional phone rows. Nothing when no phone resolves. |
| `schema_location_identifiers` | `npi`, `npi_enabled`, `va_substation_id`, `ahaid`, `hospital_ccn_id` | An array of `PropertyValue` nodes, one for each identifier present. |
| `schema_medical_codes` | `codes`: the bound value of a medical code replicator | An array of `MedicalCode` nodes with `codingSystem`, `codeValue`, `name` and `url`. Nothing when no row yields a node. |
| `schema_pronounceable_text` | `text_value`, `phonetic_text`, `in_language`, `language_standard`, `speech_to_text_markup`; or `pairs`, a list of rows with `text` and `phonetic_text` | `PronounceableText` nodes, with an extra SSML node for IPA input. Without `phonetic_text`, the text as a plain string. |
| `schema_pronouns` | `name`, `description`, `nominative`, `accusative`, `dependent_possessive`, `independent_possessive`, `reflexive` | A JSON array of the `name` followed by one `PropertyValue` node for each pronoun form given, or `name` alone when no form is given. |
| `schema_object` | `type`: a short name such as `Person` or a full `https://schema.org/` URI; `properties`: a bound map or a JSON object string. Optional: `enabled`, which suppresses the output when it is off. Where a context field is also named `schema_object`, use the alias `schema_object_tag` | A JSON object string with the `@type` as a `https://schema.org/` URI, or nothing when disabled or when no property survives. |
| `schema_org_term_uris` | `terms`: the bound value of a field that stores bare schema.org member names | A JSON array of full `https://schema.org/` URIs, duplicates removed in first-seen order. Nothing when no term resolves. |
| `schema_payment_methods` | `methods`: the bound `accepted_payment_methods` keys; `card_brands`: the bound `accepted_card_brands` keys. Optional: `output`, `accepted` (default) or `text` | With `accepted`, a JSON array of `PaymentMethod`, `CreditCard` and `PaymentCard` nodes. With `text`, a comma-joined string for `paymentAccepted` that covers check and digital wallet. Nothing when the mode has nothing to emit. |
| `schema_place` | `address`: the bound value of an `Address` field. Optional: `street_address`, `post_office_box_number`, `extended_address`, `locality`, `postal_code`, `region`, `country`, each of which overrides the same part of `address` when present | A `Place` object with a nested `PostalAddress`. An American or Canadian preset gives `addressRegion` as a `State` object and `addressCountry` as `US` or `CA`. Nothing when no address field has a value. |
| `schema_administrative_areas` | `areas`: a list of strings, grid rows with a `name`, a term or a list of terms. Optional: `fallback`, read only when `areas` yields no name | A JSON array of `AdministrativeArea` nodes with a `name`, duplicates removed in first-seen order. Nothing when neither source yields a name. |

The `get_schema_logo_urls` tag is not part of this add-on. A template that calls it needs `uams-web/aether-multisite-identities` installed, which registers the tag.

`schema_thing_from_relationship` also takes `secondary_context` (`globals`, `entries`, `assets` or `terms`), `secondary_scope`, `direct_scope`, `nested_scope`, `intermediate_scope`, `global_handle`, `global_field`, `merge_source_context`, `current_field_replicator`, `secondary_field_replicator` and `tertiary_field_replicator` with their `_relationship_field` forms, `current_limit`, `secondary_limit`, `direct_term_data_equals_field` and `direct_term_data_equals_value`. The tag's docblock in `src/Tags/SchemaThingFromRelationship.php` describes each one.

```antlers
{{ schema_ld_json }}
{{ schema_template_node id="address-template-id" }}
{{ schema_country code="US" }}
```

A page that shows an entry at an address other than the entry's own says so with two parameters of `schema_ld_json`:

```antlers
{{ schema_ld_json :page_url="permalink" main_content_type="Person|IndividualPhysician" }}
```

- `page_url` is the page's address. It replaces `{{ permalink }}` in the templates of the four slots. A node built for another entry keeps that entry's address.
- `main_content_type` is one or more schema.org types separated by `|`. They replace the types of the main content node when at least one of them is a type of its template, or a subtype of one. Otherwise the template's types stay.

The `@id` of each node stays the same, and each combination of the two has its own stored copy.

Schema template entries call tags from content, where Statamic runs only the tags on its content allow list. The add-on adds every tag in the table above except `schema_ld_json`, and the alias `schema_object_tag`, to `statamic.antlers.allowedContentTags`, keeping what the host lists there. Other content fields parsed as Antlers can then use them too. A host blocks one by listing its name followed by `:*`, such as `schema_template_node:*`, in `statamic.antlers.guardedContentTags`; the bare name does not match. `schema_template_node` builds a node from any entry that holds a `schema` value, published or not, so grant Antlers on a content field only to editors trusted with that. The relationship tags, `schema_subject_matter_keywords` among them, read what their field values, ids and handles point to. `schema_thing_from_relationship` can put the fields of any entry, asset, term or global set into the page, published or not, so treat Antlers on a content field as access to all of that content.

## Modifiers

| Modifier | Input | Output |
| --- | --- | --- |
| `digital_source_type_value_schema` | The raw `digital_source_type` group payload, such as `{{ digital_source_type \| digital_source_type_value_schema }}` | The schema.org `DigitalSource` subtype URL, or an empty string. |

The modifier needs `uams-web/aether-shared`, which the add-on already requires. The add-on adds it to `statamic.antlers.allowedContentModifiers`, so schema templates can use it. A host blocks it by listing its name in `statamic.antlers.guardedContentModifiers`.

## Identifier mergers

The add-on holds 28 classification and identifier mergers, one for each source field such as `ein` or `npi`. Another package adds its own, from its service provider's `boot()`:

```php
$this->app->make(\UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry::class)
    ->register(MyMerger::class);
```

The class implements `UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface`. Mergers run in order of class short name, whatever order they are registered in.

## Contracts a host binds

| Contract | Method | Without a binding |
| --- | --- | --- |
| `UAMSWeb\Aether\Schema\Contracts\AssetPathIndex` | `containerForPath(string $path): ?string`, returning the handle of the asset container that holds a path | A relationship field that stores a bare path is matched to an asset only by the other lookups. |
| `UAMSWeb\Aether\Schema\Contracts\OccupationOverview` | `overview(string $socCode): ?array`, returning `title` and optionally `description` | The O*NET-SOC fragment carries the code and no name or description. |

## Example

```php
// config/aether-schema.php
return [
    'audio_series_taxonomy' => 'programs',
];
```
