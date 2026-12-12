<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Support;

/**
 * The host's handles for the content the relationship resolvers read by name.
 */
final class HostHandles
{
    /**
     * The collection of subject matter entries, which have no route.
     */
    public static function subjectMatterCollection(): string
    {
        return self::read('subject_matter_collection', 'subject_matter');
    }

    /**
     * The collection of clinical specialization entries, which have no route.
     */
    public static function clinicalSpecializationsCollection(): string
    {
        return self::read('clinical_specializations_collection', 'clinical_specializations');
    }

    /**
     * The taxonomy `schema_thing_refs` reads terms from when the tag names none.
     */
    public static function geographicLocationsTaxonomy(): string
    {
        return self::read('geographic_locations_taxonomy', 'geographic_locations');
    }

    /**
     * The collection of people, as the host's `people.collection` setting names
     * it, which `aether-people` provides.
     */
    public static function peopleCollection(): string
    {
        $handle = config('people.collection');

        return \is_string($handle) && $handle !== '' ? $handle : 'people';
    }

    /**
     * An `aether-schema` config value, or the default when that is not a
     * non-empty string.
     */
    private static function read(string $key, string $default): string
    {
        $handle = config('aether-schema.'.$key);

        return \is_string($handle) && $handle !== '' ? $handle : $default;
    }
}
