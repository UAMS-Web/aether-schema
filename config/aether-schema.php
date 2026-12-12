<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Add-on configuration
|--------------------------------------------------------------------------
|
| Statamic merges this file into the application's config under the add-on's
| handle (the package name without its vendor: `aether-schema`), so
| `config('aether-schema.audio_series_taxonomy')` reads it. The host publishes it
| to its own `config/` directory with:
|
|     php artisan vendor:publish --tag=aether-schema-config
|
| Rename this file to `config/<handle>.php` when the package is renamed. Delete
| it, and the config test in `tests/Integration/ServiceProviderTest.php`, if the
| add-on has no settings.
|
| Give every setting a comment saying what it does and which values it takes,
| and a default that is safe to leave unset.
|
*/

return [

    // The handle of the taxonomy that holds audio and podcast series. A string
    // taxonomy handle; an empty value falls back to `audio_series`.
    'audio_series_taxonomy' => 'audio_series',

    // The handle of the global set whose `schema_subject` and `schema_website`
    // fields override the site defaults. A string global set handle; an empty
    // value falls back to `uams_multisite_settings`.
    'multisite_settings_global_set' => 'uams_multisite_settings',

    // The handle of the collection whose entries are the schema templates. A
    // string collection handle; an empty value falls back to `schema_objects`.
    'schema_objects_collection' => 'schema_objects',

    // The handle of the collection of subject matter entries. A string
    // collection handle; an empty value falls back to `subject_matter`.
    'subject_matter_collection' => 'subject_matter',

    // The handle of the collection of clinical specialization entries. A string
    // collection handle; an empty value falls back to `clinical_specializations`.
    'clinical_specializations_collection' => 'clinical_specializations',

    // The handle of the taxonomy `schema_thing_refs` reads when a call names
    // none. A string taxonomy handle; an empty value falls back to
    // `geographic_locations`.
    'geographic_locations_taxonomy' => 'geographic_locations',

];
