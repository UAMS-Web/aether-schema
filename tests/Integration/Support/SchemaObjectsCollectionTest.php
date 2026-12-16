<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;

it('names the schema templates collection from the config, and falls back to `schema_objects` for a value that names none', function (mixed $value, string $expected): void {
    config()->set('aether-schema.schema_objects_collection', $value);

    expect(SchemaObjectsCollection::handle())->toBe($expected);
})->with([
    'a configured handle' => ['host_schema', 'host_schema'],
    'nothing' => [null, 'schema_objects'],
    'an empty string' => ['', 'schema_objects'],
    'a number' => [5, 'schema_objects'],
]);
