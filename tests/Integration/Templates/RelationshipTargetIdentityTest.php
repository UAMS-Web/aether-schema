<?php

declare(strict_types=1);

// cspell:ignore Kahr Shi'Kahr starfleet

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\Relationship\CanonicalIdResolver;
use UAMSWeb\Aether\Schema\Templates\Relationship\TargetTemplateResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

covers(CanonicalIdResolver::class, TargetTemplateResolver::class);

beforeEach(function (): void {
    $this->stache = isolateStache();
    config()->set('schema_templates.json_ld_cache.output_enabled', false);
    // A collection without the add-on's blueprint, which uses field types of another add-on
    config()->set('aether-schema.schema_objects_collection', 'host_templates');

    identityCollection('host_templates');
    identityCollection('organizations');
    identityCollection('pages', '/{slug}');

    identityEntry('host_templates', 'organization-template', [
        'schema' => ['type' => 'Organization', 'properties' => [
            'name' => [['type' => 'antlers', 'enabled' => true, 'value' => ['code' => '{{ title }}', 'mode' => 'antlers']]],
        ]],
    ]);
    identityEntry('host_templates', 'vulcan-object', [
        'schema' => ['type' => 'CollegeOrUniversity', 'properties' => ['name' => "Vulcan Science Academy of Shi'Kahr"]],
    ]);

    app()->instance('request', Request::create('http://localhost/nowhere'));
});

afterEach(function (): void {
    File::deleteDirectory($this->stache);
});

/**
 * Save a collection with the given handle and route.
 */
function identityCollection(string $handle, ?string $route = null): void
{
    $collection = new EntryCollection;
    $collection->handle($handle);

    if ($route !== null) {
        $collection->routes($route);
    }

    $collection->save();
}

/**
 * Save an entry whose slug is its id.
 *
 * @param  array<string, mixed>  $data
 */
function identityEntry(string $collection, string $id, array $data): void
{
    $entry = new EntryModel;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * The nodes built for the organizations, with the organization template as every
 * collection's main content template.
 *
 * @param  list<string>  $ids  Related entry ids.
 * @param  array<string, mixed>  $params  Extra tag parameters.
 * @return array<array-key, mixed>
 */
function identityNodes(array $ids, array $params = []): array
{
    $cascade = double(SchemaTemplatesCascadeService::class);
    $cascade->shouldReceive('resolve')->andReturn([
        'enabled' => true,
        'main_content_entry' => 'organization-template',
        'subject_entry' => null,
        'webpage_entry' => null,
        'website_entry' => null,
    ]);
    app()->instance(SchemaTemplatesCascadeService::class, $cascade);

    $json = app(SchemaThingFromRelationshipResolver::class)->resolve(
        ['member_of' => $ids],
        $params + ['mode' => 'direct', 'current_field' => 'member_of']
    );

    return mustBeArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR), 'the nodes');
}

/**
 * The `@id` of the vulcan schema object.
 */
function identityVulcanObjectId(): string
{
    $object = Entry::find('vulcan-object');
    if (! $object instanceof EntryModel) {
        throw new RuntimeException('The vulcan schema object was not saved.');
    }

    return app(SchemaOutputService::class)->getCanonicalAtIdForSchemaEntry($object);
}

it('prints each related entry without a page, with an id of its own', function (): void {
    identityEntry('organizations', 'starfleet', ['title' => 'Starfleet Medical']);
    identityEntry('organizations', 'academy', ['title' => 'Vulcan Science Academy']);

    expect(identityNodes(['starfleet', 'academy']))->toBe([
        ['@id' => 'http://localhost#starfleet', '@type' => 'Organization', 'name' => 'Starfleet Medical'],
        ['@id' => 'http://localhost#academy', '@type' => 'Organization', 'name' => 'Vulcan Science Academy'],
    ]);
});

it('prints a target from its own schema object, under the id of that object', function (): void {
    identityEntry('organizations', 'academy', ['title' => 'Academy', 'schema_object' => ['vulcan-object']]);

    expect(identityNodes(['academy']))->toBe([
        ['@id' => identityVulcanObjectId(), '@type' => 'CollegeOrUniversity', 'name' => "Vulcan Science Academy of Shi'Kahr"],
    ]);
});

it("builds from the template the tag names, and keeps the id of the target's schema object", function (): void {
    identityEntry('organizations', 'academy', ['title' => 'Academy', 'schema_object' => 'vulcan-object']);

    expect(identityNodes(['academy'], ['schema_object' => 'organization-template']))->toBe([
        ['@id' => identityVulcanObjectId(), '@type' => 'Organization', 'name' => 'Academy'],
    ]);
});

it('ignores a schema object choice that is no entry of the schema objects collection', function (mixed $choice): void {
    identityEntry('organizations', 'starfleet', ['title' => 'Starfleet Medical']);
    identityEntry('organizations', 'academy', ['title' => 'Academy', 'schema_object' => $choice]);

    expect(identityNodes(['academy']))->toBe([
        ['@id' => 'http://localhost#academy', '@type' => 'Organization', 'name' => 'Academy'],
    ]);
})->with([
    'an entry of another collection' => [['starfleet']],
    'a missing entry' => [['gone']],
    'nothing' => [[]],
    'not an id' => [[5]],
]);

it('keeps the address of a target with a page as its id', function (array $data, string $name): void {
    /** @var array<string, mixed> $data */
    identityEntry('pages', 'clinic', ['title' => 'Clinic'] + $data);

    $nodes = identityNodes(['clinic']);

    expect($nodes)->toHaveCount(1)
        ->and(mustBeArray($nodes[0], 'the node')['@id'])->toEndWith('/clinic')
        ->and(mustBeArray($nodes[0], 'the node')['name'])->toBe($name);
})->with([
    'without a schema object' => [[], 'Clinic'],
    'with a schema object' => [['schema_object' => 'vulcan-object'], "Vulcan Science Academy of Shi'Kahr"],
]);

it("reads a term's schema object choice from its localization", function (): void {
    $taxonomy = new Taxonomy;
    $taxonomy->handle('credentials');
    $taxonomy->save();

    $term = new TaxonomyTerm;
    $term->taxonomy('credentials');
    $term->slug('md');
    $term->dataForLocale($term->defaultLocale(), ['schema_object' => 'vulcan-object']);
    $term->save();

    $stored = Term::find('credentials::md');
    if (! $stored instanceof LocalizedTerm) {
        throw new RuntimeException('The credential term was not saved.');
    }

    $canonicalIds = new CanonicalIdResolver(app(SchemaOutputService::class));

    expect($canonicalIds->ownSchemaObject($stored)?->id())->toBe('vulcan-object')
        ->and($canonicalIds->ownSchemaObject($term)?->id())->toBe('vulcan-object')
        ->and($canonicalIds->ownSchemaObject('https://example.test/'))->toBeNull();
});

it('gives one entry the same id in two properties of a page', function (): void {
    $call = [['type' => 'antlers', 'enabled' => true, 'value' => [
        'code' => '{{ schema_thing_from_relationship mode="direct" current_field="organization" schema_object="organization-template" }}',
        'mode' => 'antlers',
    ]]];
    identityEntry('host_templates', 'person-template', [
        'schema' => ['type' => 'Person', 'properties' => ['memberOf' => $call, 'worksFor' => $call]],
    ]);
    identityEntry('organizations', 'starfleet', ['title' => 'Starfleet Medical']);
    identityEntry('pages', 'mccoy', [
        'title' => 'Leonard McCoy',
        'organization' => 'starfleet',
        'schema_templates' => ['enabled' => true],
    ]);
    app()->instance('request', Request::create('http://localhost/mccoy'));

    $html = trim((string) Antlers::parse('{{ schema_ld_json main_content="person-template" }}', [], true));
    $document = mustBeArray(json_decode(
        substr($html, strlen('<script type="application/ld+json">'), -strlen('</script>')),
        true,
        512,
        JSON_THROW_ON_ERROR
    ), 'the document');
    $person = mustBeArray(mustBeArray($document['@graph'], 'the graph')[0], 'the person');

    expect(mustBeArray($person['memberOf'], 'memberOf')['@id'])->toBe('http://localhost#starfleet')
        ->and(mustBeArray($person['worksFor'], 'worksFor')['@id'])->toBe('http://localhost#starfleet');
});

it('takes the schema object a target chooses as its template', function (): void {
    identityEntry('organizations', 'academy', ['title' => 'Academy', 'schema_object' => ['vulcan-object']]);

    expect(app(TargetTemplateResolver::class)->resolveTemplateIdForTarget(Entry::find('academy')))->toBe('vulcan-object');
});

it('starts the id of an entry without a page from the application URL', function (mixed $url, string $id): void {
    config()->set('app.url', $url);
    identityEntry('organizations', 'starfleet', ['title' => 'Starfleet Medical']);

    expect(mustBeArray(identityNodes(['starfleet'])[0], 'the node')['@id'])->toBe($id);
})->with([
    'with a trailing slash' => ['http://localhost/', 'http://localhost#starfleet'],
    'not set' => [null, '#starfleet'],
    'a number' => [7, '7#starfleet'],
]);
