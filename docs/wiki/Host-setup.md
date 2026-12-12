What a site does to run Aether Schema, in the order it does it. Each step says where the work happens, what the add-on does without it, and how to confirm it. Steps 6 to 10 apply only to some sites. The [Reference](Reference.md) describes each setting and contract in full.

## 1. Require the add-on

**Where:** the site's `composer.json`.

```bash
composer require uams-web/aether-schema:^0.2
```

The site needs PHP 8.4 or later and Statamic 6.35 or later. Composer installs `uams-web/aether-enums`, `uams-web/aether-fieldtypes`, `uams-web/aether-shared` and `spatie/schema-org` with the add-on. A site that already requires one of them needs a version the add-on accepts: `aether-enums` 0.2.3, `aether-fieldtypes` 0.5.1 and `aether-shared` 0.13, or later releases below 1.0.

`aether-shared` also brings `uams-web/aether-geography`, which serves the `geographic_locations` blueprint from its own directory, so a site with its own `resources/blueprints/collections/geographic_locations/` checks that add-on's setup too.

**Without it:** nothing below applies.

**Confirm:** `composer show uams-web/aether-schema` prints the installed version.

## 2. Apply the `statamic/cms` blueprint patch

**Where:** the site's `composer.json`.

The add-on serves a blueprint from its own directory, which `statamic/cms` resolves only with a patch that is not yet in a release ([statamic/cms#15881](https://github.com/statamic/cms/pull/15881)). Apply it with `cweagans/composer-patches`:

```bash
composer config allow-plugins.cweagans/composer-patches true
composer require cweagans/composer-patches
```

Register the patch file from [`UAMS-Web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms) in `composer.json`:

```json
"extra": {
    "patches": {
        "statamic/cms": {
            "Resolve a collection blueprint served from an add-on": "https://raw.githubusercontent.com/UAMS-Web/patches-statamic-cms/v1.5.0/patches/statamic-blueprint-namespace-slash.patch"
        }
    }
}
```

```bash
composer patches-relock
composer patches-repatch
```

Commit `composer.json`, `composer.lock` and `patches.lock.json`. The server that runs `composer install` needs `git` or `patch`, and a `vendor/` directory it keeps between deployments needs `composer patches-repatch` to pick up a newly added patch.

The patch applies to `statamic/cms` 6.35.0, 6.43.2 and 6.44.3. A site held at 6.43.2 can require the whole `uams-web/patches-statamic-cms` package instead, following that package's README.

**Without it:** opening a schema template entry, or any screen that lists the collection's blueprints, fails with "Undefined array key 0".

**Confirm:** this prints one line.

```bash
grep -n "str_replace('/', '.', \$namespace)" vendor/statamic/cms/src/Fields/BlueprintRepository.php
```

## 3. Publish the Control Panel assets

**Where:** a terminal in the site, and the site's deployment.

```bash
php artisan statamic:install
```

A Statamic site normally runs this from Composer's `post-autoload-dump` script. It publishes the assets of the add-on and of the add-ons it installs, whose fieldtypes the schema template blueprint uses.

**Without it:** the Control Panel screens or some fields do not load.

**Confirm:** `public/vendor/aether-schema/` and `public/vendor/aether-fieldtypes/` hold built files.

## 4. Create the schema template collection

**Where:** the Control Panel under Collections, or `content/collections/schema_objects.yaml`.

Create a collection with the handle `schema_objects` and no route, on each site that needs templates. To use another handle, set `schema_objects_collection` in step 5. The add-on supplies the collection's blueprint, `schema_object`, and does not ship a collection definition.

```yaml
title: 'Schema Objects'
```

The blueprint's "Also inherit from" field always reads the `schema_objects` collection. A site that uses another handle overrides that field.

**Without it:** there are no templates to pick, so no node is built from one.

**Confirm:** a new entry in the collection offers a `schema` field that asks for a Schema.org type.

## 5. Publish the settings you change

**Where:** the site's `config/` directory.

Every setting has a default, so publish only what the site changes.

| Command | File | What a site sets there |
| --- | --- | --- |
| `php artisan vendor:publish --tag=aether-schema-config` | `config/aether-schema.php` | The handles of the collections, taxonomies and global set the engine reads by name. |
| `php artisan vendor:publish --tag=aether-schema-templates-config` | `config/schema_templates.php` | The JSON-LD caches, what invalidates them and what warming requests. |
| `php artisan vendor:publish --tag=aether-schema-object-config` | `config/schema_object.php` | The types each slot offers and the properties the editor hides. |

The handles and their defaults:

| Key in `aether-schema` | Default | Needed when |
| --- | --- | --- |
| `schema_objects_collection` | `schema_objects` | Always. |
| `multisite_settings_global_set` | `uams_multisite_settings` | A global set's `schema_subject` and `schema_website` fields override the site defaults, per site. |
| `audio_series_taxonomy` | `audio_series` | Entries name audio or podcast series in a `series` field. A term's `subtype` field, with `podcast` or `radio`, says which kind it is. |
| `subject_matter_collection` | `subject_matter` | Templates refer to subject matter entries. |
| `clinical_specializations_collection` | `clinical_specializations` | Templates refer to clinical specialization entries. |
| `geographic_locations_taxonomy` | `geographic_locations` | `schema_thing_refs` is called without naming a taxonomy. |

The global set and its two entries fields are the site's to create. The `schema_templates.php` settings for the caches also read the `SCHEMA_JSON_LD_*` and `SCHEMA_LD_PROFILE*` environment variables that the published file names.

A site that has none of the last five content types leaves them unset. Cache warming also treats entries of the `people.collection` collection, `people` when unset, as people.

**Without it:** the defaults apply.

**Confirm:** `php artisan config:show aether-schema` prints the values in use.

## 6. Bind the contracts

**Where:** `register()` of a service provider in the site.

Bind `AssetPathIndex` when relationship fields store bare asset paths, and `OccupationOverview` when templates carry O*NET-SOC codes and should name the occupation. Both are in `UAMSWeb\Aether\Schema\Contracts`.

```php
$this->app->singleton(AssetPathIndex::class, SiteAssetPathIndex::class);
$this->app->singleton(OccupationOverview::class, SiteOccupationOverview::class);
```

**Without it:** a bare path is matched to an asset only by the other lookups, and an occupation code is emitted with no name or description.

**Confirm:** in `php artisan tinker`, `app()->bound(\UAMSWeb\Aether\Schema\Contracts\AssetPathIndex::class)` returns `true`, and the same for `OccupationOverview`.

## 7. Register the site's own identifier mergers

**Where:** `boot()` of a service provider, in the site or in another package.

For a source field the add-on has no merger for, register a class that implements `UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface`:

```php
$this->app->make(IdentifierMergerRegistry::class)->register(MyMerger::class);
```

**Without it:** the field's value is left out of the node's identifiers.

**Confirm:** a template entry that fills the field produces the identifier in the page's JSON-LD.

## 8. Register the entry picker's scope and rule

**Where:** the site's query scopes and validation rules.

Editors who pick a referenced entry for a property need a query scope for each type, named `entries_by_schema_type_<type>` with the type name in lowercase, such as `entries_by_schema_type_medicalorganization`, and a validation rule named `entry_schema_type_in`, which receives the type as its parameter. The add-on names both and ships neither.

**Without it:** the picker lists every entry of the collection, and saving a picked value fails on the unknown rule.

**Confirm:** in a schema template, the picker for a property lists only entries of that type, and a picked entry saves.

## 9. Remove the site's own copy of the engine

**Where:** the site's code, for a site that held this engine before it installed the add-on.

Remove the site's own classes, routes, listeners, commands, fieldtypes, permissions and Vue components that the add-on now provides, so each runs once. Move changes made to `resources/blueprints/collections/schema_objects/` to `resources/blueprints/vendor/collections/schema_objects/`, and use the `::` form of the blueprint handle, as [Reference](Reference.md#fieldtypes-and-blueprint) describes. `resources/addons/schema-templates.yaml` and the `inject.schema_templates` blocks stay where they are.

**Without it:** listeners can run twice, and two copies of a tag or fieldtype claim one handle.

**Confirm:** a search of the site's `app/`, `routes/` and `resources/js/` for `SchemaTemplates`, `SchemaObject` and `SchemaType` finds no class, route or component that the add-on also provides.

## 10. Give editors the permissions

**Where:** the Control Panel under Users, then Roles. Super users need no grant.

Grant each role the permissions of the screens it uses, from the Schema Templates group:

- `edit schema site defaults`
- `edit schema section defaults`
- `edit schema blueprint defaults`
- `manage schema json ld cache`

Editors who write templates also need the entry permissions of the schema template collection.

**Without it:** Schema Templates does not appear under Tools for that user.

**Confirm:** a user with the role sees Tools, then Schema Templates, with a child item for each granted screen.

## 11. Turn schema output on

**Where:** Tools, then Schema Templates, then Site Defaults.

For each site, turn output on and pick the subject, website, webpage and main content templates. Section and blueprint defaults override whether output is on, the webpage template and the main content template. The site defaults are saved to `resources/addons/schema-templates.yaml`, and section and blueprint defaults to the collection or taxonomy YAML, so the server must be able to write those files and the site keeps them with its content.

An entry overrides the same three with a `schema_templates` value. The add-on ships no field for it, so a site whose editors set it adds one to its blueprints:

```yaml
schema_templates:
  enabled: true
  inherit_main_content_entry: false
  main_content_entry: organization
```

**Without it:** output is off, and the tag in step 12 prints nothing.

**Confirm:** the screen shows the saved choices after a reload.

## 12. Call the tag in the layout

**Where:** the layout template that renders the `<head>` element.

```antlers
{{ schema_ld_json }}
```

The tags that templates call from content are added to Statamic's content allow list by the add-on.

**Without it:** pages carry no JSON-LD.

**Confirm:** a page's source holds a `<script type="application/ld+json">` element with an `@graph`. Identifiers that do not come from a page's own URL are built from `APP_URL`, so check that it is the site's public address.

## 13. Set up caching

**Where:** `config/schema_templates.php`, the site's cache store and its deployment.

- List under `json_ld_cache.invalidate_entry_collections`, `.invalidate_global_set_handles` and `.invalidate_taxonomies` every handle whose saves change what pages print. All three are empty by default.
- Use a cache store that supports atomic locks, such as `file`, `database` or `redis`. Servers that serve one site share the store.
- Run `php artisan schema-templates:clear-json-ld-cache` in a deployment that changes how JSON-LD is built.
- To build pages ahead of visitors, set `json_ld_cache.warm` and run `php artisan schema-templates:warm-json-ld-cache`, from the deployment or the site's scheduler. The command requests the pages over HTTP, so the site must answer at its own URL. The add-on schedules nothing.

- With Statamic's static caching on, set `static_caching.invalidation` rules for the same content, or clear the static cache after such an edit. The add-on keeps a page served without current JSON-LD out of the static cache, and never removes a page already stored in it.

**Without it:** an edit to content that other pages print shows on them only once their cached JSON-LD expires, after `ttl_seconds`, one hour by default, and a statically cached page keeps it until that cache drops the page.

**Confirm:** save an entry of a listed collection, then open Tools, then Schema Templates, then JSON-LD cache: Bust generation has gone up.
