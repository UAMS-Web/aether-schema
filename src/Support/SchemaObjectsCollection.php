<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Support;

/**
 * The handle of the collection whose entries are the schema templates.
 */
final class SchemaObjectsCollection
{
    private const string DEFAULT_HANDLE = 'schema_objects';

    /**
     * The `aether-schema.schema_objects_collection` config value, or the default
     * when that is not a non-empty string.
     */
    public static function handle(): string
    {
        $handle = config('aether-schema.schema_objects_collection');

        return \is_string($handle) && $handle !== '' ? $handle : self::DEFAULT_HANDLE;
    }
}
