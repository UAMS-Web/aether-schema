<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Antlers;
use UAMSWeb\Aether\Schema\ServiceProvider;
use UAMSWeb\Aether\Schema\Tags\GetSchemaSlot;
use UAMSWeb\Aether\Schema\Tags\SchemaCountry;
use UAMSWeb\Aether\Schema\Tags\SchemaLdJson;
use UAMSWeb\Aether\Schema\Tags\SchemaTemplateNode;

beforeEach(function (): void {
    $this->stache = isolateStache();
    config()->set('schema_templates.json_ld_cache.output_enabled', false);
});

afterEach(function (): void {
    File::deleteDirectory($this->stache);
});

/**
 * Save a collection with the given handle and route.
 */
function graphCollection(string $handle, ?string $route = null): void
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
function graphEntry(string $collection, string $id, array $data): void
{
    $entry = new EntryModel;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * A page at `/about` with JSON-LD switched on, and the request pointed at it.
 *
 * @param  string  $collection  Handle of the collection that holds the schema templates.
 */
function graphFixture(string $collection = 'schema_objects'): void
{
    graphCollection($collection);
    graphCollection('pages', '/{slug}');

    graphEntry($collection, 'postal-address', [
        'title' => 'Address template',
        'schema' => [
            'type' => 'PostalAddress',
            'properties' => ['addressLocality' => 'Springfield'],
        ],
    ]);

    graphEntry($collection, 'organization', [
        'title' => 'Organization template',
        'schema' => [
            'type' => 'Organization',
            'properties' => [
                'name' => 'Example Clinic',
                'address' => [
                    ['type' => 'antlers', 'enabled' => true, 'value' => [
                        'code' => '{{ schema_template_node id="postal-address" }}',
                        'mode' => 'antlers',
                    ]],
                ],
            ],
        ],
        'duns' => [['type' => 'duns', 'value' => '123456789']],
        'naics' => [['type' => 'naics', 'value' => '622110']],
    ]);

    graphEntry('pages', 'about', [
        'title' => 'About',
        'schema_templates' => ['enabled' => true],
    ]);

    app()->instance('request', Request::create('http://localhost/about'));
}

/**
 * The document inside the script tag that `{{ schema_ld_json }}` renders.
 *
 * @return array<array-key, mixed>
 */
function renderedGraph(string $template): array
{
    // As a layout would call it: a trusted template
    $html = trim((string) Antlers::parse($template, [], true));

    expect($html)->toStartWith('<script type="application/ld+json">')->toEndWith('</script>');

    $json = substr($html, strlen('<script type="application/ld+json">'), -strlen('</script>'));

    return mustBeArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR), 'the JSON-LD document');
}

it('registers the four tags under their handles', function (string $handle, string $class): void {
    expect(app('statamic.tags')->get($handle))->toBe($class);
})->with([
    'schema_ld_json' => ['schema_ld_json', SchemaLdJson::class],
    'schema_template_node' => ['schema_template_node', SchemaTemplateNode::class],
    'get_schema_slot' => ['get_schema_slot', GetSchemaSlot::class],
    'schema_country' => ['schema_country', SchemaCountry::class],
]);

it('lets schema templates call their tags from content, and no others', function (): void {
    graphFixture();
    $parse = fn (string $template): string => (string) Antlers::parse($template);
    $emitter = '{{ schema_ld_json main_content="organization" }}';

    expect($parse('{{ schema_country code="US" }}'))->toContain('United States of America')
        ->and((string) Antlers::parse($emitter, [], true))->toContain('application/ld+json')
        ->and($parse($emitter))->toBe('')
        ->and(config('statamic.antlers.allowedContentTags'))->toContain('@default', 'get_schema_slot', 'schema_template_node');
});

/**
 * The document the fixture composes.
 *
 * @return array<string, mixed>
 */
function expectedGraph(): array
{
    return [
        '@context' => 'https://schema.org',
        '@graph' => [[
            '@id' => 'http://localhost#organization',
            '@type' => 'Organization',
            'name' => 'Example Clinic',
            'address' => [
                '@id' => 'http://localhost#postal-address',
                '@type' => 'PostalAddress',
                'addressLocality' => 'Springfield',
            ],
            'duns' => '123456789',
            'iso6523Code' => '0060:123456789',
            'naics' => '622110',
            'identifier' => [
                [
                    '@type' => 'PropertyValue',
                    'name' => 'D-U-N-S',
                    'alternateName' => [
                        'D-U-N-S Number',
                        'DUNS Number',
                        'DUNS',
                        'Data Universal Numbering System Number',
                        'Data Universal Numbering System',
                        'Dun & Bradstreet D-U-N-S Number',
                        'Dun & Bradstreet DUNS Number',
                        'Dun & Bradstreet DUNS',
                        'Dun & Bradstreet Data Universal Numbering System Number',
                        'Dun & Bradstreet Data Universal Numbering System',
                    ],
                    'propertyID' => 'https://www.wikidata.org/wiki/Property:P2771',
                    'value' => '123456789',
                    '@id' => 'http://localhost#organization-duns',
                ],
                [
                    '@type' => 'PropertyValue',
                    'name' => 'NAICS code',
                    'alternateName' => [
                        'NAICS industry classification code',
                        'NAICS industry classification',
                        'NAICS',
                        'North American Industry Classification System code',
                        'North American Industry Classification System',
                    ],
                    'propertyID' => [
                        'https://www.wikidata.org/wiki/Property:P3224',
                        'https://purl.org/ctdl/terms/naics',
                    ],
                    'value' => '622110',
                    '@id' => 'http://localhost#organization-naics',
                ],
            ],
        ]],
    ];
}

it('lets a host block a tag from content', function (): void {
    config()->set('statamic.antlers.guardedContentTags', ['schema_country:*']);

    expect((string) Antlers::parse('a{{ schema_country code="US" }}b'))->toBe('ab');
});

it('renders a graph with classifications, identifiers and a nested template node', function (): void {
    graphFixture();

    expect(renderedGraph('{{ schema_ld_json main_content="organization" }}'))->toBe(expectedGraph());
});

it('reads the schema templates from the collection the host names', function (): void {
    config()->set('aether-schema.schema_objects_collection', 'host_templates');
    graphFixture('host_templates');

    expect(renderedGraph('{{ schema_ld_json main_content="organization" }}'))->toBe(expectedGraph());
});

it('does not treat another collection as the schema templates', function (): void {
    graphFixture('host_templates');

    expect(renderedGraph('{{ schema_ld_json main_content="organization" }}'))->not->toBe(expectedGraph());
});

it('adds its content tags to what the host already lists', function (mixed $listed, mixed $expected): void {
    config()->set('statamic.antlers.allowedContentTags', $listed);
    $provider = app()->getProvider(ServiceProvider::class);

    new ReflectionMethod(ServiceProvider::class, 'allowContentTags')->invoke($provider);

    expect(config('statamic.antlers.allowedContentTags'))->toBe($expected);
})->with(function (): array {
    $tags = [
        'get_schema_slot', 'get_schema_slot:*',
        'schema_administrative_areas', 'schema_administrative_areas:*',
        'schema_amenity_features', 'schema_amenity_features:*',
        'schema_country', 'schema_country:*',
        'schema_geo_coordinates', 'schema_geo_coordinates:*',
        'schema_language', 'schema_language:*',
        'schema_languages', 'schema_languages:*',
        'schema_location_contact_points', 'schema_location_contact_points:*',
        'schema_location_identifiers', 'schema_location_identifiers:*',
        'schema_medical_codes', 'schema_medical_codes:*',
        'schema_object', 'schema_object:*',
        'schema_object_tag', 'schema_object_tag:*',
        'schema_org_term_uris', 'schema_org_term_uris:*',
        'schema_payment_methods', 'schema_payment_methods:*',
        'schema_place', 'schema_place:*',
        'schema_pronounceable_text', 'schema_pronounceable_text:*',
        'schema_pronouns', 'schema_pronouns:*',
        'schema_subject_matter_keywords', 'schema_subject_matter_keywords:*',
        'schema_template_node', 'schema_template_node:*',
        'schema_thing_from_relationship', 'schema_thing_from_relationship:*',
        'schema_thing_refs', 'schema_thing_refs:*',
    ];

    return [
        'nothing listed' => [null, ['@default', ...$tags]],
        'an explicit list without the defaults' => [['partial:*'], ['partial:*', ...$tags]],
        'a tag already listed' => [['schema_country', 'partial:*'], ['schema_country', 'partial:*', ...array_values(array_diff($tags, ['schema_country']))]],
        'a single string' => ['partial:*', ['partial:*', ...$tags]],
    ];
});

/**
 * A person with an address of their own, described by a web page node and a person node.
 */
function lensFixture(): void
{
    // A collection without the add-on's blueprint, which uses field types of another add-on
    config()->set('aether-schema.schema_objects_collection', 'host_templates');
    graphFixture('host_templates');

    $address = [['type' => 'antlers', 'enabled' => true, 'value' => ['code' => '{{ permalink }}', 'mode' => 'antlers']]];

    graphEntry('host_templates', 'profile-page', [
        'title' => 'Profile page template',
        'schema' => ['type' => 'ProfilePage', 'properties' => ['url' => $address]],
    ]);
    graphEntry('host_templates', 'colleague', [
        'title' => 'Colleague template',
        'schema' => ['type' => 'Person', 'properties' => ['url' => $address]],
    ]);
    graphEntry('host_templates', 'person', [
        'title' => 'Person template',
        'schema' => ['type' => ['Person', 'WebPageElement'], 'properties' => [
            'url' => $address,
            'colleague' => [['type' => 'antlers', 'enabled' => true, 'value' => [
                'code' => '{{ schema_thing_from_relationship mode="direct" current_field="colleague" schema_object="colleague" }}',
                'mode' => 'antlers',
            ]]],
        ]],
    ]);

    graphEntry('pages', 'mccoy', ['title' => 'Leonard McCoy']);
    graphEntry('pages', 'spock', [
        'title' => 'Spock',
        'colleague' => 'mccoy',
        'schema_templates' => ['enabled' => true],
    ]);

    app()->instance('request', Request::create('http://localhost/spock'));
}

/**
 * The web page and person nodes of the fixture, with the given parameters added to the tag.
 *
 * @return array{array<array-key, mixed>, array<array-key, mixed>}
 */
function lensNodes(string $parameters = ''): array
{
    $graph = mustBeArray(renderedGraph('{{ schema_ld_json webpage="profile-page" main_content="person" '.$parameters.' }}')['@graph'], 'the graph');

    return [mustBeArray($graph[0], 'the web page node'), mustBeArray($graph[1], 'the person node')];
}

it('gives the nodes of a page the address that the page names, and no other entry', function (): void {
    lensFixture();

    [$ownPage, $ownPerson] = lensNodes();
    [$page, $person] = lensNodes('page_url="http://localhost/provider/spock"');

    expect($ownPage['url'])->toBe('http://localhost/spock')
        ->and($ownPerson['url'])->toBe('http://localhost/spock')
        ->and($page)->toBe([...$ownPage, 'url' => 'http://localhost/provider/spock'])
        ->and($person)->toBe([...$ownPerson, 'url' => 'http://localhost/provider/spock'])
        ->and(mustBeArray($person['colleague'], 'the colleague')['url'])->toBe('http://localhost/mccoy');
});

it('keeps the address of the entry when the page names an empty one', function (string $address): void {
    lensFixture();

    expect(lensNodes('page_url="'.$address.'"'))->toBe(lensNodes());
})->with(['empty' => [''], 'blank' => ['  ']]);

it('gives the main content node the types that the page names', function (): void {
    lensFixture();

    [$ownPage, $ownPerson] = lensNodes();
    [$page, $person] = lensNodes('main_content_type="Person | IndividualPhysician|WebPageElement"');

    expect($ownPerson['@type'])->toBe(['Person', 'WebPageElement'])
        ->and($person['@type'])->toBe(['Person', 'IndividualPhysician', 'WebPageElement'])
        ->and([...$person, '@type' => null])->toBe([...$ownPerson, '@type' => null])
        ->and($page)->toBe($ownPage)
        ->and(mustBeArray($person['colleague'], 'the colleague')['@type'])->toBe('Person');
});

it('keeps the types of the template when the page names none that fits it', function (string $types): void {
    lensFixture();

    expect(lensNodes('main_content_type="'.$types.'"'))->toBe(lensNodes());
})->with(['none' => [''], 'an unrelated type' => ['Recipe'], 'not a type' => ['Nonsense']]);

it('stores one copy for each address and set of types', function (): void {
    lensFixture();
    config()->set('schema_templates.json_ld_cache.enabled', true);
    config()->set('schema_templates.json_ld_cache.output_enabled', true);

    $pages = [
        '' => ['http://localhost/spock', ['Person', 'WebPageElement']],
        'page_url="http://localhost/provider/spock"' => ['http://localhost/provider/spock', ['Person', 'WebPageElement']],
        'page_url="http://localhost/faculty/spock"' => ['http://localhost/faculty/spock', ['Person', 'WebPageElement']],
        'page_url="http://localhost/provider/spock" main_content_type="Person|IndividualPhysician"' => ['http://localhost/provider/spock', ['Person', 'IndividualPhysician']],
    ];

    $renderEach = function () use ($pages): void {
        foreach ($pages as $parameters => [$address, $types]) {
            [, $person] = lensNodes($parameters);

            expect($person['url'])->toBe($address)->and($person['@type'])->toBe($types);
        }
    };

    // The second round reads what the first one stored
    $renderEach();
    $renderEach();
});
