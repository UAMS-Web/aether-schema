# Aether Schema

A Statamic add-on for the shared schema-template engine and its resolvers, so any add-on that emits structured data can reach them without the UAMS site.

The engine is moving here from the site in slices; so far the add-on holds its support and per-request state classes, its identifier mergers, the defaults cascade and JSON-LD caches, the output service, the relationship resolvers, seven template tags, the JSON-LD cache invalidation and commands, the Schema Templates Control Panel screens, and the `schema_object` and `schema_type` fieldtypes with the `schema_objects` blueprint, listed on the wiki `Reference` page. What moves, and in what order, is listed by [`UAMS-Web/aether-schema#3`](https://github.com/UAMS-Web/aether-schema/issues/3).

## Requirements

- PHP 8.4 or later
- Statamic 6.35 or later
- `uams-web/aether-enums` 0.2.3 or later, `uams-web/aether-fieldtypes` 0.5.1 or later, `uams-web/aether-shared` 0.13 or later and `spatie/schema-org` 5, which Composer installs with the add-on
- The `statamic-blueprint-namespace-slash.patch` of [`UAMS-Web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms), applied to `statamic/cms`: without it, resolving the blueprint the add-on serves to the `schema_objects` collection fails
- A host that edits templates also registers the `entries_by_schema_type_*` query scope and the `entry_schema_type_in` validation rule, described on the wiki `Reference` page

## Installation

```bash
composer require uams-web/aether-schema
```

Statamic discovers the service provider through `extra.laravel.providers` in `composer.json`, so there is nothing to register by hand. To change the add-on's settings, publish its configuration to the host's `config/` directory:

```bash
php artisan vendor:publish --tag=aether-schema-config
```

## License

MIT. See [`LICENSE`](LICENSE).

## Development

- [Development guide](docs/DEVELOPMENT.md): the host application the add-on is exercised in, and the commands to run.
- [Submission checklist](docs/SUBMISSION.md): the Packagist and Marketplace steps.
- `composer ci` runs the gate: repository guards, Pint, Rector, Larastan and Pest.
