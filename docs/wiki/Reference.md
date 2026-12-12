The settings the add-on reads.

## Configuration

Publish the file with `php artisan vendor:publish --tag=aether-schema-config`, then set keys in `config/aether-schema.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `audio_series_taxonomy` | A taxonomy handle | `audio_series` | The taxonomy that holds audio and podcast series. An entry's `series` field is read as a series only when it targets this taxonomy. An empty or non-string value falls back to the default. |

The composition profiler also reads two keys under `schema_templates`, which the add-on does not publish yet; a host sets them in its own `config/schema_templates.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `schema_templates.json_ld_compose_profile.enabled` | Boolean | `false` | Logs a profile of each JSON-LD composition. |
| `schema_templates.json_ld_compose_profile.top_n` | Positive integer | `10` | How many of the slowest samples the profile reports. |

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
