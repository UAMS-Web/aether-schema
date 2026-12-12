The settings the add-on reads.

## Configuration

Publish the file with `php artisan vendor:publish --tag=aether-schema-config`, then set keys in `config/aether-schema.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `audio_series_taxonomy` | A taxonomy handle | `audio_series` | The taxonomy that holds audio and podcast series. An entry's `series` field is read as a series only when it targets this taxonomy. An empty or non-string value falls back to the default. |

## Example

```php
// config/aether-schema.php
return [
    'audio_series_taxonomy' => 'programs',
];
```
