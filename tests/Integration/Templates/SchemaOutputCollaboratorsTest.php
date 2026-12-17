<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\MedicalOrganizationSubtypeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\PodcastEpisodeAtTypeResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaClassificationsIdentifiersMerger;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\CanonicalAtIdResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\JsonLdBuildProgress;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Tests\Support\SchemaOutputStubs;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaOutputCollaborators::class, SchemaOutputService::class);

/**
 * Read a private property of a collaborator.
 */
function outputPartProperty(object $owner, string $property): mixed
{
    $class = $owner instanceof MockInterface ? get_parent_class($owner) : $owner::class;

    return new ReflectionProperty($class === false ? $owner::class : $class, $property)->getValue($owner);
}

/**
 * The collaborators wired around the container's services, with the given hook.
 */
function outputParts(?Closure $decorate = null, ?Closure $buildNode = null, ?Closure $nodeIds = null): SchemaOutputCollaborators
{
    return SchemaOutputCollaborators::make(
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        $buildNode ?? fn (): null => null,
        $nodeIds ?? fn (): string => '',
        $decorate,
    );
}

it('hands the services it was given to the collaborators that use them', function (): void {
    $deduplication = app(SchemaJsonLdAtIdDeduplication::class);
    $coordinator = app(SchemaJsonLdSchemaObjectEmissionCoordinator::class);
    $profiler = app(JsonLdCompositionProfiler::class);

    $parts = SchemaOutputCollaborators::make($deduplication, $coordinator, $profiler, fn (): null => null, fn (): string => '');

    expect(outputPartProperty($parts->propertyValues, 'jsonLdAtIdDeduplication'))->toBe($deduplication)
        ->and(outputPartProperty($parts->inflater, 'jsonLdAtIdDeduplication'))->toBe($deduplication)
        ->and(outputPartProperty($parts->propertyValues, 'schemaObjectEmissionCoordinator'))->toBe($coordinator)
        ->and(outputPartProperty($parts->propertyValues, 'jsonLdCompositionProfiler'))->toBe($profiler)
        ->and(outputPartProperty($parts->termsAugment, 'jsonLdCompositionProfiler'))->toBe($profiler);
});

it('hands the node closures to the collaborators that call back into the service', function (): void {
    $buildNode = fn (): null => null;
    $nodeIds = fn (): string => 'id';

    $parts = outputParts(buildNode: $buildNode, nodeIds: $nodeIds);

    expect(outputPartProperty($parts->propertyValues, 'buildNode'))->toBe($buildNode)
        ->and(outputPartProperty($parts->propertyValues, 'nodeIds'))->toBe($nodeIds)
        ->and(outputPartProperty($parts->inflater, 'buildNode'))->toBe($buildNode);
});

it('shares one instance of each collaborator between the classes that depend on it', function (): void {
    $parts = outputParts();

    expect(outputPartProperty($parts->termsFields, 'identityKeys'))->toBe($parts->identityKeys)
        ->and(outputPartProperty($parts->termsAugment, 'identityKeys'))->toBe($parts->identityKeys)
        ->and(outputPartProperty($parts->termsAugment, 'progress'))->toBe($parts->progress)
        ->and(outputPartProperty($parts->termsAugment, 'templateReferences'))->toBe($parts->templateReferences)
        ->and(outputPartProperty($parts->termsAugment, 'termsFields'))->toBe($parts->termsFields)
        ->and(outputPartProperty($parts->termsAugment, 'termSlugs'))->toBe($parts->termSlugs)
        ->and(outputPartProperty($parts->entriesFields, 'identityKeys'))->toBe($parts->identityKeys)
        ->and(outputPartProperty($parts->entriesFields, 'templateReferences'))->toBe($parts->templateReferences)
        ->and(outputPartProperty($parts->contextBuilder, 'identityKeys'))->toBe($parts->identityKeys)
        ->and(outputPartProperty($parts->primaryTerm, 'contextBuilder'))->toBe($parts->contextBuilder)
        ->and(outputPartProperty($parts->inflater, 'watermarks'))->toBe($parts->watermarks)
        ->and(outputPartProperty($parts->propertyValues, 'progress'))->toBe($parts->progress)
        ->and(outputPartProperty($parts->propertyValues, 'templateReferences'))->toBe($parts->templateReferences)
        ->and(outputPartProperty($parts->propertyValues, 'termsFields'))->toBe($parts->termsFields)
        ->and(outputPartProperty($parts->propertyValues, 'termsAugment'))->toBe($parts->termsAugment)
        ->and(outputPartProperty($parts->propertyValues, 'entriesFields'))->toBe($parts->entriesFields)
        ->and(outputPartProperty($parts->propertyValues, 'contextBuilder'))->toBe($parts->contextBuilder)
        ->and(outputPartProperty($parts->propertyValues, 'primaryTerm'))->toBe($parts->primaryTerm)
        ->and(outputPartProperty($parts->propertyValues, 'effectiveSchema'))->toBe($parts->effectiveSchema)
        ->and(outputPartProperty($parts->canonicalIds, 'effectiveSchema'))->toBe($parts->effectiveSchema)
        ->and(outputPartProperty($parts->canonicalIds, 'watermarks'))->toBe($parts->watermarks)
        ->and(outputPartProperty($parts->canonicalIds, 'propertyValues'))->toBe($parts->propertyValues);
});

it('wires the collaborator the hook returns into the classes that depend on it', function (): void {
    $replacement = new class extends EffectiveSchemaResolver {};

    $parts = outputParts(fn (object $built): object => $built instanceof EffectiveSchemaResolver ? $replacement : $built);

    expect($parts->effectiveSchema)->toBe($replacement)
        ->and(outputPartProperty($parts->canonicalIds, 'effectiveSchema'))->toBe($replacement)
        ->and(outputPartProperty($parts->propertyValues, 'effectiveSchema'))->toBe($replacement);
});

it('refuses a replacement that is not the class it replaces', function (): void {
    outputParts(fn (object $built): object => new stdClass);
})->throws(LogicException::class, 'The decorated collaborator is not a');

it('passes each collaborator through the hook once, in the order it is built', function (): void {
    $seen = [];

    outputParts(function (object $built) use (&$seen): object {
        $seen[] = $built::class;

        return $built;
    });

    expect($seen)->toHaveCount(14)
        ->and(array_unique($seen))->toHaveCount(14)
        ->and($seen[0])->toBe(JsonLdBuildProgress::class)
        ->and($seen[13])->toBe(CanonicalAtIdResolver::class);
});

it('builds each collaborator once per service', function (): void {
    $service = app(SchemaOutputService::class);
    $parts = new ReflectionMethod($service, 'parts');

    expect($parts->invoke($service))->toBeInstanceOf(SchemaOutputCollaborators::class)
        ->and($parts->invoke($service))->toBe($parts->invoke($service));
});

it('wires a collaborator stubbed on the partial mock into the classes that call it', function (): void {
    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])->makePartial()->shouldAllowMockingProtectedMethods();

    SchemaOutputStubs::on($service, 'getEffectiveSchema')->andReturn(['type' => 'Thing']);

    $parts = mustBe(SchemaOutputCollaborators::class, new ReflectionMethod(SchemaOutputService::class, 'parts')->invoke($service), 'the collaborators');

    expect($parts->effectiveSchema)->toBeInstanceOf(MockInterface::class)
        ->and(outputPartProperty($parts->canonicalIds, 'effectiveSchema'))->toBe($parts->effectiveSchema)
        ->and($parts->effectiveSchema->getEffectiveSchema(new Entry))->toBe(['type' => 'Thing']);
});

it('hands each public method the service moved to a collaborator on to that collaborator', function (): void {
    /** @var SchemaOutputService&MockInterface $service */
    $service = Mockery::mock(SchemaOutputService::class, [
        app(SchemaTemplatesCascadeService::class),
        app(SchemaClassificationsIdentifiersMerger::class),
        app(SchemaJsonLdAtIdDeduplication::class),
        app(SchemaJsonLdSchemaObjectEmissionCoordinator::class),
        app(JsonLdCompositionProfiler::class),
        app(MedicalOrganizationSubtypeAtTypeResolver::class),
        app(PodcastEpisodeAtTypeResolver::class),
    ])->makePartial()->shouldAllowMockingProtectedMethods();

    $entry = new Entry;

    SchemaOutputStubs::on($service, 'buildFlattenedSchemaAntlersContextFromDataObject')->once()->with($entry)->andReturn(['flat' => 'context']);
    SchemaOutputStubs::on($service, 'getCanonicalAtIdForSchemaEntry')->once()->with($entry)->andReturn('https://example.test/#e1');
    SchemaOutputStubs::on($service, 'previewCanonicalAtIdForSchemaObjectTemplate')->once()->with('t1', $entry, ['g1'], ['a' => 1], null)->andReturn('https://example.test/#t1');

    $bag = new SchemaTemplateInstanceWatermarkBag;
    SchemaOutputStubs::on($service, 'reserveTemplateInstanceIndexesForCachedNodeFragment')->once()->with(['n' => 'x'], ['e1' => true], ['g1'], $bag)->andReturn(true);
    SchemaOutputStubs::on($service, 'replayEmitSideEffectsFromCachedNodeFragment')->once();

    $emittedEntryIds = [];
    $emittedNodeIds = [];
    $materialized = [];

    expect($service->buildFlattenedSchemaAntlersContextFromDataObject($entry))->toBe(['flat' => 'context'])
        ->and($service->getCanonicalAtIdForSchemaEntry($entry))->toBe('https://example.test/#e1')
        ->and($service->previewCanonicalAtIdForSchemaObjectTemplate('t1', $entry, ['g1'], ['a' => 1]))->toBe('https://example.test/#t1')
        ->and($service->reserveTemplateInstanceIndexesForCachedNodeFragment(['n' => 'x'], ['e1' => true], ['g1'], $bag))->toBeTrue();

    $service->replayEmitSideEffectsFromCachedNodeFragment(['n'], $emittedEntryIds, $emittedNodeIds, $materialized);
});
