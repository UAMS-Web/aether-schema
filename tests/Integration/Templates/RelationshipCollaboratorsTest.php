<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use UAMSWeb\Aether\Schema\Templates\Relationship\RelationshipCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

uses(MockeryPHPUnitIntegration::class);

covers(RelationshipCollaborators::class, SchemaThingFromRelationshipResolver::class);

/**
 * Read a private property of a collaborator.
 */
function collaboratorProperty(object $owner, string $property): mixed
{
    return new ReflectionProperty($owner, $property)->getValue($owner);
}

it('hands the services it was given to the collaborators that use them', function (): void {
    $output = double(SchemaOutputService::class);
    $cascade = double(SchemaTemplatesCascadeService::class);

    $parts = RelationshipCollaborators::make($output, $cascade);

    expect(collaboratorProperty($parts->contextBuilder, 'schemaOutputService'))->toBe($output)
        ->and(collaboratorProperty($parts->targetTemplates, 'cascadeService'))->toBe($cascade);
});

it('shares one instance of each collaborator between the classes that depend on it', function (): void {
    $parts = RelationshipCollaborators::make(double(SchemaOutputService::class), double(SchemaTemplatesCascadeService::class));

    expect(collaboratorProperty($parts->directCollector, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->secondaryCollector, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->tertiaryCollector, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->globalCollector, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->termFilter, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->keywords, 'targetNormalizer'))->toBe($parts->targetNormalizer)
        ->and(collaboratorProperty($parts->directCollector, 'valueReader'))->toBe($parts->valueReader)
        ->and(collaboratorProperty($parts->replicatorExtractor, 'valueReader'))->toBe($parts->valueReader)
        ->and(collaboratorProperty($parts->directCollector, 'replicatorExtractor'))->toBe($parts->replicatorExtractor)
        ->and(collaboratorProperty($parts->keywords, 'directCollector'))->toBe($parts->directCollector)
        ->and(collaboratorProperty($parts->keywords, 'contextEntities'))->toBe($parts->contextEntities)
        ->and(collaboratorProperty($parts->targetTemplates, 'canonicalIds'))->toBe($parts->canonicalIds)
        ->and(collaboratorProperty($parts->targetTemplates, 'contextBuilder'))->toBe($parts->contextBuilder);
});

it('builds each collaborator once per resolver', function (): void {
    $resolver = new SchemaThingFromRelationshipResolver(
        double(SchemaOutputService::class),
        double(SchemaTemplatesCascadeService::class),
        new SchemaJsonLdAtIdDeduplication
    );
    $parts = new ReflectionMethod($resolver, 'parts');

    expect($parts->invoke($resolver))->toBeInstanceOf(RelationshipCollaborators::class)
        ->and($parts->invoke($resolver))->toBe($parts->invoke($resolver));
});
