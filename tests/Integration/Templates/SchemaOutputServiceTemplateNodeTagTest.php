<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry as EntryModel;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersContextBuilder;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\AntlersTemplateReferences;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\CanonicalAtIdResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EntriesFieldHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\JsonLdBuildProgress;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\JsonLdGraphInflater;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\ObjectIdentityKeys;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PrimaryRelatedTaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\PropertyValueResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TemplateInstanceWatermarks;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermsLikeAugmentHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermsLikeBlueprintFields;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\TermSlugHydrator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateNodeBuildStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Tests\Support\SchemaOutputMethod;
use UAMSWeb\Aether\Schema\Tests\Support\SchemaOutputStubs;

uses(MockeryPHPUnitIntegration::class);

covers(
    SchemaOutputService::class,
    AntlersContextBuilder::class,
    AntlersTemplateReferences::class,
    CanonicalAtIdResolver::class,
    EffectiveSchemaResolver::class,
    EntriesFieldHydrator::class,
    JsonLdBuildProgress::class,
    JsonLdGraphInflater::class,
    ObjectIdentityKeys::class,
    PrimaryRelatedTaxonomyTerm::class,
    PropertyValueResolver::class,
    SchemaOutputCollaborators::class,
    TemplateInstanceWatermarks::class,
    TermSlugHydrator::class,
    TermsLikeAugmentHydrator::class,
    TermsLikeBlueprintFields::class,
);

/**
 * Pins the branches of {@see SchemaOutputService::buildSchemaTemplateNodeJsonForTag()}
 * that run when the `schema_template_node` tag is used outside an embedded schema
 * template (no emit context), and the two empty outputs: no usable id, and no id
 * that resolves to a node. Also pins the null-entity return of
 * `resolveGraphEntryIdsForEntity()`. The entity, graph ids and node builder are
 * stubbed on a partial mock, so each branch is asserted on its own.
 */

/**
 * The service as a partial mock.
 */
function sosTagService(): SchemaOutputService&MockInterface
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

    return $service;
}

/**
 * Stub the node builder to answer from a map, recording what each call received.
 *
 * @param  array<array-key, array<string, mixed>|null>  $nodes  Node by template entry id.
 * @param  list<array<string, mixed>>  $calls  Each call's arguments, by reference.
 */
function sosTagNodes(SchemaOutputService&MockInterface $service, array $nodes, array &$calls): void
{
    $service->shouldReceive('schemaObjectEntryToNode')->andReturnUsing(
        function (string $id, mixed $entity, array $graphEntryIds, array $visitedIds, array &$emittedEntryIds, array &$emittedNodeIds, array &$materialized, array $antlersContext, mixed $bag) use ($nodes, &$calls): ?array {
            $calls[] = [
                'id' => $id,
                'entity' => $entity,
                'graph' => $graphEntryIds,
                'visited' => $visitedIds,
                'emittedEntryIds' => $emittedEntryIds,
                'emittedNodeIds' => $emittedNodeIds,
                'materialized' => $materialized,
                'context' => $antlersContext,
                'bag' => $bag,
            ];

            return $nodes[$id] ?? null;
        }
    );
}

it('returns an empty string when no template id is usable', function (array $ids): void {
    /** @var array<int, string> $templateIds */
    $templateIds = $ids;
    $service = sosTagService();
    $service->shouldNotReceive('schemaObjectEntryToNode');

    expect($service->buildSchemaTemplateNodeJsonForTag($templateIds, null))->toBe('');
})->with([
    'no ids' => [[]],
    'only empty ids' => [['', '']],
]);

it('builds a standalone node against the current entity and its graph ids', function (): void {
    /** @var EntryModel&MockInterface $entity */
    $entity = Mockery::mock(EntryModel::class);
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn($entity);
    $graphLookups = [];
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturnUsing(function (mixed $seen) use (&$graphLookups): array {
        $graphLookups[] = $seen;

        return ['slot-1'];
    });
    $calls = [];
    sosTagNodes($service, ['tpl-1' => ['@type' => 'Organization', '@id' => 'https://example.test/#tpl-1', 'name' => 'Example']], $calls);

    $json = $service->buildSchemaTemplateNodeJsonForTag(['tpl-1', 'tpl-1', ''], null, ['k' => 'v']);

    expect(json_decode($json, true))->toBe(['@type' => 'Organization', '@id' => 'https://example.test/#tpl-1', 'name' => 'Example']);
    expect($graphLookups)->toHaveCount(1);
    expect($graphLookups[0])->toBe($entity);
    expect($calls)->toHaveCount(1);
    expect($calls[0]['id'])->toBe('tpl-1');
    expect($calls[0]['entity'])->toBe($entity);
    expect($calls[0]['graph'])->toBe(['slot-1']);
    expect($calls[0]['visited'])->toBe([]);
    expect($calls[0]['emittedEntryIds'])->toBe([]);
    expect($calls[0]['emittedNodeIds'])->toBe([]);
    expect($calls[0]['materialized'])->toBe([]);
    expect($calls[0]['context'])->toBe(['k' => 'v']);
    expect($calls[0]['bag'])->toBeInstanceOf(SchemaTemplateInstanceWatermarkBag::class);
});

it('returns an empty string when no template id resolves to a node', function (): void {
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn(null);
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturn([]);
    $calls = [];
    sosTagNodes($service, [], $calls);

    expect($service->buildSchemaTemplateNodeJsonForTag(['tpl-1', 'tpl-2'], null))->toBe('');
    expect(array_column($calls, 'id'))->toBe(['tpl-1', 'tpl-2']);
});

it('skips a template id that resolves to no node and keeps the rest', function (): void {
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn(null);
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturn([]);
    $calls = [];
    sosTagNodes($service, ['tpl-2' => ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']], $calls);

    expect(json_decode($service->buildSchemaTemplateNodeJsonForTag(['tpl-1', 'tpl-2'], null), true))
        ->toBe(['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']);
});

it('reads no graph ids for a missing entity', function (): void {
    $method = new SchemaOutputMethod(SchemaOutputService::class, 'resolveGraphEntryIdsForEntity');

    expect($method->invoke(sosTagService(), null))->toBe([]);
});

it('reads graph ids for an entity from its resolved cascade', function (): void {
    /** @var EntryContract&MockInterface $entity */
    $entity = Mockery::mock(EntryModel::class);
    /** @var SchemaTemplatesCascadeService&MockInterface $cascade */
    $cascade = Mockery::mock(SchemaTemplatesCascadeService::class);
    $cascade->shouldReceive('resolve')->once()->with($entity)->andReturn([]);

    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        $cascade,
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])->makePartial();

    expect(new SchemaOutputMethod(SchemaOutputService::class, 'resolveGraphEntryIdsForEntity')->invoke($service, $entity))->toBe([]);
});

/**
 * An emit context over the given emitted node ids and materialized full-node ids.
 *
 * @param  array<int, string>  $emittedEntryIds
 * @param  array<string, bool>  $emittedNodeIds
 * @param  array<string, bool>  $materialized
 */
function sosTagContext(array $emittedEntryIds = [], array $emittedNodeIds = [], array $materialized = []): SchemaTemplateEmitContext
{
    return new SchemaTemplateEmitContext($emittedEntryIds, $emittedNodeIds, $materialized, ['slot-1'], null, new SchemaTemplateInstanceWatermarkBag);
}

it('emits a reference for an id that is still building, and builds the next id', function (): void {
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn(null);
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturn([]);
    SchemaOutputStubs::on($service, 'canonicalAtIdForReentrantSchemaTemplateNode')->with('tpl-1')->andReturn('https://example.test/#tpl-1');
    $calls = [];
    sosTagNodes($service, ['tpl-2' => ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']], $calls);

    SchemaTemplateNodeBuildStack::push('tpl-1');
    try {
        $json = $service->buildSchemaTemplateNodeJsonForTag(['tpl-1', 'tpl-2'], null);
    } finally {
        SchemaTemplateNodeBuildStack::pop();
    }

    expect(json_decode($json, true))->toBe([['@id' => 'https://example.test/#tpl-1'], ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']])
        ->and(array_column($calls, 'id'))->toBe(['tpl-2']);
});

it('marks each id as building while its node is built', function (): void {
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn(null);
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturn([]);
    $building = [];
    $service->shouldReceive('schemaObjectEntryToNode')->andReturnUsing(function (string $id) use (&$building): ?array {
        $building[] = SchemaTemplateNodeBuildStack::contains($id);

        return null;
    });

    $service->buildSchemaTemplateNodeJsonForTag(['tpl-1'], null);

    expect($building)->toBe([true])
        ->and(SchemaTemplateNodeBuildStack::contains('tpl-1'))->toBeFalse();
});

it('compacts an id already fully emitted in the nested graph, and builds the next id', function (): void {
    $service = sosTagService();
    SchemaOutputStubs::on($service, 'previewCanonicalAtIdForSchemaObjectTemplate')->andReturnUsing(fn (string $id): string => 'https://example.test/#'.$id);
    $calls = [];
    sosTagNodes($service, ['tpl-2' => ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']], $calls);
    $context = sosTagContext([], ['https://example.test/#tpl-1' => true], ['https://example.test/#tpl-1' => true]);

    $json = $service->buildSchemaTemplateNodeJsonForTag(['tpl-1', 'tpl-2'], $context);

    expect(json_decode($json, true))->toBe([['@id' => 'https://example.test/#tpl-1'], ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2']])
        ->and(array_column($calls, 'id'))->toBe(['tpl-2']);
});

it('tracks a nested full node once among the emitted entry ids, matched strictly', function (): void {
    $service = sosTagService();
    SchemaOutputStubs::on($service, 'previewCanonicalAtIdForSchemaObjectTemplate')->andReturn(null);
    $calls = [];
    sosTagNodes($service, [
        '10' => ['@type' => 'Person', '@id' => 'https://example.test/#10'],
        'tpl-2' => ['@type' => 'Person', '@id' => 'https://example.test/#tpl-2'],
        'tpl-3' => ['@id' => 'https://example.test/#tpl-3'],
    ], $calls);
    $context = sosTagContext(['1e1', 'tpl-2']);

    $service->buildSchemaTemplateNodeJsonForTag(['10', 'tpl-2', 'tpl-3'], $context);

    expect($context->emittedEntryIds)->toBe(['1e1', 'tpl-2', '10']);
});

it('returns an empty string when the built node cannot be encoded', function (): void {
    $service = sosTagService();
    $service->shouldReceive('resolveEntity')->andReturn(null);
    $service->shouldReceive('resolveGraphEntryIdsForEntity')->andReturn([]);
    $calls = [];
    sosTagNodes($service, ['tpl-1' => ['@type' => 'Thing', '@id' => 'https://example.test/#tpl-1', 'name' => "\xB1\x31"]], $calls);

    expect($service->buildSchemaTemplateNodeJsonForTag(['tpl-1'], null))->toBe('');
});
