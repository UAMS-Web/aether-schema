<?php

declare(strict_types=1);

use Statamic\Entries\Entry as EntryModel;
use UAMSWeb\Aether\Schema\Support\HostHandles;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

/**
 * A route-less entry of a collection.
 */
function entryWithoutRoute(string $collection): EntryModel
{
    $entry = double(EntryModel::class);
    $entry->shouldReceive('absoluteUrl')->andReturnNull();
    $entry->shouldReceive('url')->andReturnNull();
    $entry->shouldReceive('slug')->andReturn('biology');
    $entry->shouldReceive('collectionHandle')->andReturn($collection);
    $entry->shouldReceive('id')->andReturn('e1');
    $entry->shouldReceive('value')->andReturnNull();

    return $entry;
}

/**
 * The `@id` the resolver gives an entity, against a template fallback.
 */
function canonicalIdFor(EntryModel $entry): mixed
{
    $resolver = app(SchemaThingFromRelationshipResolver::class);

    return relationshipHelper($resolver, 'resolveCanonicalIdForEntity')($entry);
}

it('gives a subject of the configured collection the id of its path', function (string $key, string $default): void {
    $usual = canonicalIdFor(entryWithoutRoute($default));

    expect($usual)->not->toBeNull()
        ->and(canonicalIdFor(entryWithoutRoute('host_things')))->not->toBe($usual);

    config()->set('aether-schema.'.$key, 'host_things');

    expect(canonicalIdFor(entryWithoutRoute('host_things')))->toBe($usual)
        ->and(canonicalIdFor(entryWithoutRoute($default)))->not->toBe($usual);
})->with([
    'subject matter' => ['subject_matter_collection', 'subject_matter'],
    'clinical specializations' => ['clinical_specializations_collection', 'clinical_specializations'],
]);

it('falls back to the default handle for a value that names none', function (mixed $value): void {
    config()->set('aether-schema.subject_matter_collection', $value);
    config()->set('aether-schema.clinical_specializations_collection', $value);
    config()->set('aether-schema.geographic_locations_taxonomy', $value);

    expect(HostHandles::subjectMatterCollection())->toBe('subject_matter')
        ->and(HostHandles::clinicalSpecializationsCollection())->toBe('clinical_specializations')
        ->and(HostHandles::geographicLocationsTaxonomy())->toBe('geographic_locations');
})->with([
    'nothing' => [null],
    'an empty string' => [''],
    'a number' => [5],
]);

it('names the people collection from the host setting, and falls back to `people` for a value that names none', function (mixed $value, string $expected): void {
    config()->set('people.collection', $value);

    expect(HostHandles::peopleCollection())->toBe($expected);
})->with([
    'a configured handle' => ['staff', 'staff'],
    'nothing' => [null, 'people'],
    'an empty string' => ['', 'people'],
    'a number' => [5, 'people'],
]);
