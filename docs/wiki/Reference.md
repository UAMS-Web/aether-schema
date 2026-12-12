The settings the add-on reads.

## Configuration

Publish the file with `php artisan vendor:publish --tag=aether-schema-config`, then set keys in `config/aether-schema.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `audio_series_taxonomy` | A taxonomy handle | `audio_series` | The taxonomy that holds audio and podcast series. An entry's `series` field is read as a series only when it targets this taxonomy. An empty or non-string value falls back to the default. |
| `multisite_settings_global_set` | A global set handle | `uams_multisite_settings` | The global set whose `schema_subject` and `schema_website` fields override the site defaults. An empty or non-string value falls back to the default. |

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

The add-on does not yet read the invalidation lists or the warm settings; the listener and the warm command move later.

Site defaults are read from `resources/addons/schema-templates.yaml`. Section and blueprint defaults are read from the `inject.schema_templates` block of the collection or taxonomy.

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
| `UAMSWeb\Aether\Schema\Contracts\OccupationOverview` | `overview(string $socCode): ?array`, returning `title` and optionally `description` | The O*NET-SOC fragment carries the code and no name or description. |

## Example

```php
// config/aether-schema.php
return [
    'audio_series_taxonomy' => 'programs',
];
```
