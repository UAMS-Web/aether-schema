<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

/**
 * The collaborators `SchemaThingFromRelationshipResolver` delegates to, each with
 * one responsibility, wired once in {@see self::make()} so no class builds its own.
 */
final class RelationshipCollaborators
{
    public function __construct(
        public readonly RelationshipProfileRecorder $profiler,
        public readonly RelationshipValueReader $valueReader,
        public readonly RelationshipTargetNormalizer $targetNormalizer,
        public readonly ReplicatorTargetExtractor $replicatorExtractor,
        public readonly DirectModeTargetCollector $directCollector,
        public readonly SecondaryModeTargetCollector $secondaryCollector,
        public readonly TertiaryModeTargetCollector $tertiaryCollector,
        public readonly GlobalModeTargetCollector $globalCollector,
        public readonly DirectTermDataEqualsFilter $termFilter,
        public readonly CanonicalIdResolver $canonicalIds,
        public readonly TargetTemplateContextBuilder $contextBuilder,
        public readonly TargetTemplateResolver $targetTemplates,
        public readonly ContextEntityResolver $contextEntities,
        public readonly SubjectMatterKeywordResolver $keywords,
    ) {}

    /**
     * Wire the collaborators around the services the resolver was constructed with.
     */
    public static function make(SchemaOutputService $schemaOutputService, SchemaTemplatesCascadeService $cascadeService): self
    {
        $profiler = new RelationshipProfileRecorder;
        $valueReader = new RelationshipValueReader;
        $targetNormalizer = new RelationshipTargetNormalizer;
        $replicatorExtractor = new ReplicatorTargetExtractor($valueReader);
        $directCollector = new DirectModeTargetCollector($valueReader, $targetNormalizer, $replicatorExtractor);
        $secondaryCollector = new SecondaryModeTargetCollector($valueReader, $targetNormalizer, $replicatorExtractor);
        $tertiaryCollector = new TertiaryModeTargetCollector($valueReader, $targetNormalizer, $replicatorExtractor);
        $globalCollector = new GlobalModeTargetCollector($valueReader, $targetNormalizer);
        $termFilter = new DirectTermDataEqualsFilter($targetNormalizer);
        $canonicalIds = new CanonicalIdResolver($schemaOutputService);
        $contextBuilder = new TargetTemplateContextBuilder($schemaOutputService);
        $targetTemplates = new TargetTemplateResolver($cascadeService, $canonicalIds, $contextBuilder);
        $contextEntities = new ContextEntityResolver;
        $keywords = new SubjectMatterKeywordResolver($targetNormalizer, $directCollector, $secondaryCollector, $tertiaryCollector, $contextEntities);

        return new self(
            profiler: $profiler,
            valueReader: $valueReader,
            targetNormalizer: $targetNormalizer,
            replicatorExtractor: $replicatorExtractor,
            directCollector: $directCollector,
            secondaryCollector: $secondaryCollector,
            tertiaryCollector: $tertiaryCollector,
            globalCollector: $globalCollector,
            termFilter: $termFilter,
            canonicalIds: $canonicalIds,
            contextBuilder: $contextBuilder,
            targetTemplates: $targetTemplates,
            contextEntities: $contextEntities,
            keywords: $keywords,
        );
    }
}
