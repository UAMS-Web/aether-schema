What a site does to run Aether Schema, in the order it does it. Each step says where the work happens, what the add-on does without it, and how to confirm it. Steps 6 to 10 apply only to some sites. The [Reference](Reference.md) describes each setting and contract in full.

## 1. Require the add-on

**Where:** the site's `composer.json`.

```bash
composer require uams-web/aether-schema
```

The site needs PHP 8.4 or later and Statamic 6.35 or later. Composer installs `uams-web/aether-enums`, `uams-web/aether-fieldtypes`, `uams-web/aether-shared` and `spatie/schema-org` with the add-on. A site that already requires one of them needs a version the add-on accepts: `aether-enums` 0.2.3, `aether-fieldtypes` 0.5.1 and `aether-shared` 0.13, or later releases below 1.0.

**Without it:** nothing below applies.

**Confirm:** `composer show uams-web/aether-schema` prints the installed version.

## 2. Apply the `statamic/cms` blueprint patch

**Where:** the site's `composer.json`.

The add-on serves a blueprint from its own directory, which Statamic resolves only with the `statamic-blueprint-namespace-slash.patch` of [`UAMS-Web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms). The package carries that patch with others, is installed from its repository, and requires one exact `statamic/cms` version, which its `composer.json` names:

```bash
composer config repositories.patches-statamic-cms vcs https://github.com/UAMS-Web/patches-statamic-cms.git
composer config allow-plugins.cweagans/composer-patches true
composer require cweagans/composer-patches uams-web/patches-statamic-cms
composer patches-relock
composer patches-repatch
```

A site on another `statamic/cms` version applies the one patch file through `cweagans/composer-patches` itself.

**Without it:** loading a schema template entry or listing the collection's blueprints fails with "Undefined array key 0".

**Confirm:** `patches.lock.json` lists `statamic-blueprint-namespace-slash.patch`, and after step 4 a new entry in the collection opens in the Control Panel.

## 3. Publish the Control Panel assets

**Where:** a terminal in the site, and the site's deployment.

```bash
php artisan vendor:publish --tag=aether-schema --force
```

`php artisan statamic:install`, which a Statamic site normally runs from Composer's `post-autoload-dump` script, publishes them too.

**Without it:** the Control Panel screens and fieldtypes do not load.

**Confirm:** `public/vendor/aether-schema/build/` holds the built files.

## 4. Create the schema template collection

**Where:** the Control Panel under Collections, or `content/collections/schema_objects.yaml`.

Create a collection with the handle `schema_objects` and no route, on each site that needs templates. To use another handle, set `schema_objects_collection` in step 5. The add-on supplies the collection's blueprint, `schema_object`, and does not ship a collection definition.

```yaml
title: 'Schema Objects'
```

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
| `audio_series_taxonomy` | `audio_series` | Entries name audio or podcast series in a `series` field. |
| `subject_matter_collection` | `subject_matter` | Templates refer to subject matter entries. |
| `clinical_specializations_collection` | `clinical_specializations` | Templates refer to clinical specialization entries. |
| `geographic_locations_taxonomy` | `geographic_locations` | `schema_thing_refs` is called without naming a taxonomy. |

A site that has none of the last five content types leaves them unset. Cache warming also treats entries of the `people.collection` collection, `people` when unset, as people.

**Without it:** the defaults apply.

**Confirm:** `php artisan config:show aether-schema` prints the values in use.

## 6. Bind the contracts

**Where:** `register()` of a service provider in the site.

Bind `UAMSWeb\Aether\Schema\Contracts\AssetPathIndex` when relationship fields store bare asset paths, and `UAMSWeb\Aether\Schema\Contracts\OccupationOverview` when templates carry O*NET-SOC codes and should name the occupation.

```php
$this->app->singleton(AssetPathIndex::class, SiteAssetPathIndex::class);
$this->app->singleton(OccupationOverview::class, SiteOccupationOverview::class);
```

**Without it:** a bare path is matched to an asset only by the other lookups, and an occupation code is emitted with no name or description.

**Confirm:** `app()->bound(AssetPathIndex::class)` returns `true` in `php artisan tinker`.

## 7. Register the site's own identifier mergers

**Where:** `boot()` of a service provider, in the site or in another package.

For a source field the add-on has no merger for:

```php
$this->app->make(IdentifierMergerRegistry::class)->register(MyMerger::class);
```

**Without it:** the field's value is left out of the node's identifiers.

**Confirm:** a template entry that fills the field produces the identifier in the page's JSON-LD.

## 8. Register the entry picker's scope and rule

**Where:** the site's query scopes and validation rules.

Editors who pick a referenced entry for a property need a query scope named `entries_by_schema_type_<type>` and a validation rule named `entry_schema_type_in`. The add-on names both and ships neither.

**Without it:** the picker lists every entry of the collection, and saving a picked value fails on the unknown rule.

**Confirm:** pick an entry for a property in a schema template and save it.

## 9. Remove the site's own copy of the engine

**Where:** the site's code, for a site that held this engine before it installed the add-on.

Remove the site's own classes, routes, listeners, commands, fieldtypes, permissions and Vue components that the add-on now provides, so each runs once. Move changes made to `resources/blueprints/collections/schema_objects/` to `resources/blueprints/vendor/collections/schema_objects/`, and use the `::` form of the blueprint handle, as [Reference](Reference.md#fieldtypes-and-blueprint) describes. `resources/addons/schema-templates.yaml` and the `inject.schema_templates` blocks stay where they are.

**Without it:** listeners can run twice, and two copies of a tag or fieldtype claim one handle.

**Confirm:** `php artisan route:list --name=schema-templates` lists each route once, from the add-on's controllers.

## 10. Give editors the permissions

**Where:** the Control Panel under Users, then Roles. Super users need no grant.

Grant each role the permissions of the screens it uses, from the Schema Templates group:

- `edit schema site defaults`
- `edit schema section defaults`
- `edit schema blueprint defaults`
- `manage schema json ld cache`

**Without it:** Schema Templates does not appear under Tools for that user.

**Confirm:** a user with the role sees Tools, then Schema Templates, with a child item for each granted screen.

## 11. Turn schema output on

**Where:** Tools, then Schema Templates, then Site Defaults.

For each site, turn output on and pick the subject, website, webpage and main content templates. Section and blueprint defaults, and an entry's `schema_templates` field, override them. The site defaults are saved to `resources/addons/schema-templates.yaml`, and section and blueprint defaults to the collection or taxonomy YAML, so keep both with the site's content.

**Without it:** output is off, and the tag in step 12 prints nothing.

**Confirm:** the screen shows the saved choices after a reload.

## 12. Call the tag in the layout

**Where:** the layout template that renders the `<head>` element.

```antlers
{{ schema_ld_json }}
```

The tags that templates call from content are added to Statamic's content allow list by the add-on.

**Without it:** pages carry no JSON-LD.

**Confirm:** a page's source holds a `<script type="application/ld+json">` element with an `@graph`. Node identifiers are built from `APP_URL`, so check that it is the site's public address.

## 13. Set up caching

**Where:** `config/schema_templates.php`, the site's cache store and its deployment.

- List under `json_ld_cache.invalidate_entry_collections`, `.invalidate_global_set_handles` and `.invalidate_taxonomies` every handle whose saves change what pages print. All three are empty by default.
- Use a cache store that supports atomic locks. Laravel's built-in drivers do. Servers that serve one site share the store.
- Run `php artisan schema-templates:clear-json-ld-cache` in a deployment that changes how JSON-LD is built.
- To build pages ahead of visitors, set `json_ld_cache.warm` and run `php artisan schema-templates:warm-json-ld-cache`, from the deployment or the site's scheduler. The command requests the pages over HTTP, so the site must answer at its own URL. The add-on schedules nothing.

Statamic's static cache needs no setup: the add-on keeps a page served without current JSON-LD out of it.

**Without it:** an edit to content that other pages print shows on them only after `ttl_seconds`, one hour by default.

**Confirm:** save an entry of a listed collection, then open Tools, then Schema Templates, then JSON-LD cache: Bust generation has gone up.
