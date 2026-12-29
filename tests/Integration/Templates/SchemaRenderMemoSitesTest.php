<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Value;
use Statamic\Query\Builder;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersContextBuilder;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersTemplateReferences;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PrimaryRelatedTaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermSlugHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Tests\Support\SchemaOutputMethod;

uses(MockeryPHPUnitIntegration::class);

covers(
    AntlersTemplateReferences::class,
    EffectiveSchemaResolver::class,
    PrimaryRelatedTaxonomyTerm::class,
    TermSlugHydrator::class,
    SchemaOutputService::class,
);

/**
 * Pins that one JSON-LD compose reads each entry, term and augmented value once, where
 * the repeated property parses of a profile otherwise read the same Stache item
 * thousands of times (UAMS-Web/aether-schema#96), and that nothing is kept once the
 * compose ends.
 *
 * @command  vendor/bin/pest tests/Integration/Templates/SchemaRenderMemoSitesTest.php
 */
beforeEach(function (): void {
    app()->instance('request', Request::create('/'));
});

/**
 * A mocked entry with a stored `schema`.
 */
function renderMemoEntry(string $id, mixed $schema): EntryModel&MockInterface
{
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('get')->with('schema')->andReturn($schema);
    $entry->shouldReceive('get')->with('inherit_from')->andReturn(null);

    return $entry;
}

/**
 * The effective-schema resolver with each entry's structure parent given by id.
 *
 * @param  array<string, string|null>  $parents  Parent id by entry id
 */
function renderMemoResolver(array $parents): EffectiveSchemaResolver&MockInterface
{
    /** @var EffectiveSchemaResolver&MockInterface $resolver */
    $resolver = Mockery::mock(EffectiveSchemaResolver::class)
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $resolver->shouldReceive('getStructureParentId')
        ->andReturnUsing(function (EntryModel $entry) use ($parents): ?string {
            $id = $entry->id();

            return \is_string($id) ? ($parents[$id] ?? null) : null;
        });

    return $resolver;
}

it('looks up a structure parent once per render', function (): void {
    $lookups = [];
    $parent = renderMemoEntry('p-1', ['type' => 'Thing', 'properties' => ['description' => 'From parent']]);
    EntryFacade::partialMock()->shouldReceive('find')->andReturnUsing(function (string $id) use ($parent, &$lookups): ?EntryModel {
        $lookups[] = $id;

        return $id === 'p-1' ? $parent : null;
    });
    $entry = renderMemoEntry('e-1', ['type' => 'Thing', 'properties' => ['name' => 'X']]);
    $resolver = renderMemoResolver(['e-1' => 'p-1']);

    $render = RenderScopedMemo::begin();
    $first = $resolver->getEffectiveSchema($entry);
    $second = $resolver->getEffectiveSchema($entry);
    RenderScopedMemo::end($render);

    expect($first)->toBe(['type' => 'Thing', 'properties' => ['description' => 'From parent', 'name' => 'X']])
        ->and($second)->toBe($first)
        ->and($lookups)->toBe(['p-1']);
});

it('looks up a structure parent every time outside a render', function (): void {
    $lookups = [];
    $parent = renderMemoEntry('p-1', ['type' => 'Thing', 'properties' => []]);
    EntryFacade::partialMock()->shouldReceive('find')->andReturnUsing(function (string $id) use ($parent, &$lookups): EntryModel {
        $lookups[] = $id;

        return $parent;
    });
    $entry = renderMemoEntry('e-1', ['type' => 'Thing', 'properties' => []]);
    $resolver = renderMemoResolver(['e-1' => 'p-1']);

    $resolver->getEffectiveSchema($entry);
    $resolver->getEffectiveSchema($entry);

    expect($lookups)->toBe(['p-1', 'p-1']);
});

it('tells the same entry apart by the chain already walked', function (): void {
    $entry = renderMemoEntry('e-1', ['type' => 'Thing', 'properties' => ['name' => 'X']]);
    $resolver = renderMemoResolver([]);

    $render = RenderScopedMemo::begin();
    $fresh = $resolver->getEffectiveSchema($entry);
    $revisited = $resolver->getEffectiveSchema($entry, ['e-1']);
    RenderScopedMemo::end($render);

    expect($fresh)->toBe(['type' => 'Thing', 'properties' => ['name' => 'X']])
        ->and($revisited)->toBe(['type' => 'Thing', 'properties' => ['name' => 'X']]);
});

it('never merges two entries that have no id', function (): void {
    /** @var EntryModel&MockInterface $one */
    $one = Mockery::mock(EntryModel::class);
    $one->shouldReceive('id')->andReturn(null);
    $one->shouldReceive('get')->with('schema')->andReturn(['type' => 'Thing', 'properties' => ['name' => 'one']]);
    $one->shouldReceive('get')->with('inherit_from')->andReturn(null);
    /** @var EntryModel&MockInterface $two */
    $two = Mockery::mock(EntryModel::class);
    $two->shouldReceive('id')->andReturn(null);
    $two->shouldReceive('get')->with('schema')->andReturn(['type' => 'Thing', 'properties' => ['name' => 'two']]);
    $two->shouldReceive('get')->with('inherit_from')->andReturn(null);
    $resolver = renderMemoResolver([]);

    $render = RenderScopedMemo::begin();
    $first = $resolver->getEffectiveSchema($one);
    $second = $resolver->getEffectiveSchema($two);
    RenderScopedMemo::end($render);

    expect($first['properties'] ?? null)->toBe(['name' => 'one'])
        ->and($second['properties'] ?? null)->toBe(['name' => 'two']);
});

it('never merges two entries whose id says nothing', function (mixed $id): void {
    $entries = array_map(function (string $name) use ($id): EntryModel&MockInterface {
        /** @var EntryModel&MockInterface $entry */
        $entry = Mockery::mock(EntryModel::class);
        $entry->shouldReceive('id')->andReturn($id);
        $entry->shouldReceive('get')->with('schema')->andReturn(['type' => 'Thing', 'properties' => ['name' => $name]]);
        $entry->shouldReceive('get')->with('inherit_from')->andReturn(null);

        return $entry;
    }, ['one', 'two']);
    $resolver = renderMemoResolver([]);

    $render = RenderScopedMemo::begin();
    $names = array_map(fn (EntryModel $entry): mixed => $resolver->getEffectiveSchema($entry)['properties']['name'] ?? null, $entries);
    RenderScopedMemo::end($render);

    expect($names)->toBe(['one', 'two']);
})->with([
    'an empty string' => [''],
    'false' => [false],
]);

it('keeps apart an id and chain that join to the same text as another pair', function (string $id, string $walked): void {
    $resolver = renderMemoResolver([]);

    $render = RenderScopedMemo::begin();
    $resolver->getEffectiveSchema(renderMemoEntry('ab', ['type' => 'Thing', 'properties' => ['name' => 'ab']]));
    $second = $resolver->getEffectiveSchema(renderMemoEntry($id, ['type' => 'Thing', 'properties' => ['name' => $id]]), [$walked]);
    RenderScopedMemo::end($render);

    expect($second['properties'] ?? null)->toBe(['name' => $id]);
})->with([
    'id then chain' => ['a', 'b'],
    'chain then id' => ['b', 'a'],
]);

it('resolves an entry again for a chain it has not been walked from', function (): void {
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn('e-1');
    $entry->shouldReceive('get')->with('schema')->twice()->andReturn(['type' => 'Thing', 'properties' => ['name' => 'X']]);
    $entry->shouldReceive('get')->with('inherit_from')->andReturn(null);
    $resolver = renderMemoResolver([]);

    $render = RenderScopedMemo::begin();
    $resolver->getEffectiveSchema($entry);
    $resolver->getEffectiveSchema($entry, ['another']);
    RenderScopedMemo::end($render);
});

it('closes its memo scope when a compose ends', function (): void {
    new SchemaOutputMethod(SchemaOutputService::class, 'composeJsonLdOutputScriptTagForResolvedSlots')
        ->invoke(app(SchemaOutputService::class), Mockery::mock(EntryContract::class)->shouldIgnoreMissing(), null, null, null, null);

    $runs = 0;
    $factory = function () use (&$runs): int {
        return ++$runs;
    };
    RenderScopedMemo::remember('bucket', 'key', $factory);
    RenderScopedMemo::remember('bucket', 'key', $factory);

    expect($runs)->toBe(2);
});

it('looks up the context entity of a template once per render', function (): void {
    Data::partialMock()->shouldReceive('find')->once()->with('entry-1')->andReturn(null);
    $references = app(AntlersTemplateReferences::class);

    $render = RenderScopedMemo::begin();
    $references->fillMissingSimpleTemplateVariablesWithNull('{{ title }}', ['id' => 'entry-1'], []);
    $references->fillMissingSimpleTemplateVariablesWithNull('{{ caption }}', ['id' => 'entry-1'], []);
    RenderScopedMemo::end($render);
});

it('looks up the context entity of a template every time outside a render', function (): void {
    Data::partialMock()->shouldReceive('find')->twice()->with('entry-1')->andReturn(null);
    $references = app(AntlersTemplateReferences::class);

    $references->fillMissingSimpleTemplateVariablesWithNull('{{ title }}', ['id' => 'entry-1'], []);
    $references->fillMissingSimpleTemplateVariablesWithNull('{{ caption }}', ['id' => 'entry-1'], []);
});

/**
 * Answer every term query from one term, and record the slug each one asked for.
 *
 * @param  list<string>  $slugs  Every slug queried, by reference
 */
function renderMemoTermQueries(array &$slugs): void
{
    /** @var TaxonomyTerm&MockInterface $term */
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('id')->andReturn('taxonomy::term');

    TermFacade::shouldReceive('query')->andReturnUsing(function () use ($term, &$slugs): Builder {
        /** @var Builder&MockInterface $builder */
        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('where')->andReturnUsing(function (string $field, string $slug) use ($builder, &$slugs): Builder {
            $slugs[] = $slug;

            return $builder;
        });
        $builder->shouldReceive('get')->andReturn(collect([$term]));

        return $builder;
    });
}

it('queries each term slug once per render, whichever list asks for it', function (): void {
    $slugs = [];
    renderMemoTermQueries($slugs);
    $hydrator = app(TermSlugHydrator::class);

    $render = RenderScopedMemo::begin();
    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['alpha', 'beta']);
    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['alpha', 'gamma']);
    RenderScopedMemo::end($render);

    expect($slugs)->toBe(['alpha', 'beta', 'gamma']);
});

it('queries a term slug every time outside a render', function (): void {
    $slugs = [];
    renderMemoTermQueries($slugs);
    $hydrator = app(TermSlugHydrator::class);

    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['alpha', 'beta']);
    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['alpha', 'gamma']);

    expect($slugs)->toBe(['alpha', 'beta', 'alpha', 'gamma']);
});

it('keeps a term slug that matches no term as one lookup too', function (): void {
    $slugs = [];
    TermFacade::shouldReceive('query')->andReturnUsing(function () use (&$slugs): Builder {
        /** @var Builder&MockInterface $builder */
        $builder = Mockery::mock(Builder::class);
        $builder->shouldReceive('where')->andReturnUsing(function (string $field, string $slug) use ($builder, &$slugs): Builder {
            $slugs[] = $slug;

            return $builder;
        });
        $builder->shouldReceive('get')->andReturn(collect());

        return $builder;
    });
    $hydrator = app(TermSlugHydrator::class);

    $render = RenderScopedMemo::begin();
    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['missing', 'a']);
    $hydrator->memoizedHydrateRawTermSlugValueToAugmentedValue(['missing', 'b']);
    RenderScopedMemo::end($render);

    expect($slugs)->toBe(['missing', 'a', 'b']);
});

/**
 * The primary-term injector, a terms value that counts its augmentations, and the overlay that names it.
 *
 * @return array{PrimaryRelatedTaxonomyTerm, Value&MockInterface, LocalizedTerm&MockInterface}
 */
function renderMemoPrimaryTerm(int $augmentations): array
{
    /** @var LocalizedTerm&MockInterface $localized */
    $localized = Mockery::mock(LocalizedTerm::class);
    /** @var TaxonomyTerm&MockInterface $term */
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('inDefaultLocale')->andReturn($localized);
    /** @var Value&MockInterface $value */
    $value = Mockery::mock(Value::class);
    $value->shouldReceive('value')->times($augmentations)->andReturn($term);

    return [new PrimaryRelatedTaxonomyTerm(app(AntlersContextBuilder::class)), $value, $localized];
}

it('augments a terms value once per render however many properties read it', function (): void {
    [$primary, $value, $localized] = renderMemoPrimaryTerm(1);

    $render = RenderScopedMemo::begin();
    $first = $primary->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(['activity' => $value], ['activity' => 'x']);
    $second = $primary->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(['activity' => $value], ['activity' => 'x']);
    RenderScopedMemo::end($render);

    expect($first[SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM])->toBe($localized)
        ->and($second[SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM])->toBe($localized);
});

it('augments a terms value again outside a render', function (): void {
    [$primary, $value] = renderMemoPrimaryTerm(2);

    $primary->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(['activity' => $value], ['activity' => 'x']);
    $primary->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(['activity' => $value], ['activity' => 'x']);
});

it('augments a terms value again in the next render', function (): void {
    [$primary, $value] = renderMemoPrimaryTerm(2);

    for ($pass = 0; $pass < 2; $pass++) {
        $render = RenderScopedMemo::begin();
        $primary->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(['activity' => $value], ['activity' => 'x']);
        RenderScopedMemo::end($render);
    }
});

/**
 * Compose the JSON-LD of an entity whose one graph node is built by the given callback.
 *
 * @param  Closure(): array<string, mixed>  $buildNode  Stands in for the node build, where a compose does its reads
 */
function renderMemoCompose(Closure $buildNode): string
{
    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('schemaObjectEntryToNode')->andReturnUsing($buildNode);

    /** @var EntryContract&MockInterface $entity */
    $entity = Mockery::mock(EntryContract::class);

    $composed = new SchemaOutputMethod(SchemaOutputService::class, 'composeJsonLdOutputScriptTagForResolvedSlots')
        ->invoke($service, $entity, 'subject-entry', null, null, null);

    return \is_string($composed) ? $composed : '';
}

it('keeps reads for the length of one compose and no longer', function (): void {
    $runs = 0;
    $read = function () use (&$runs): string {
        return RenderScopedMemo::remember('bucket', 'key', function () use (&$runs): string {
            $runs++;

            return 'built';
        });
    };

    $composed = renderMemoCompose(function () use ($read): array {
        $read();
        $read();

        return ['@type' => 'Thing', '@id' => 'https://example.test/#thing'];
    });

    expect($composed)->toContain('"@type":"Thing"')
        ->and($runs)->toBe(1);

    // The next compose, such as a deferred rebuild, reads content afresh
    $read();

    expect($runs)->toBe(2);
});

it('ends the render scope when a compose fails', function (): void {
    $runs = 0;
    $read = function () use (&$runs): string {
        return RenderScopedMemo::remember('bucket', 'key', function () use (&$runs): string {
            $runs++;

            return 'built';
        });
    };

    expect(fn (): string => renderMemoCompose(function () use ($read): array {
        $read();

        throw new RuntimeException('the build failed');
    }))->toThrow(RuntimeException::class, 'the build failed');

    // One read inside the failed compose, then two that each build, because no scope is left open
    $read();
    $read();

    expect($runs)->toBe(3);
});
