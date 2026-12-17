<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Closure;
use LogicException;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;

/**
 * The collaborators `SchemaOutputService` delegates to, each with one responsibility,
 * wired once in {@see self::make()} so no class builds its own.
 */
final class SchemaOutputCollaborators
{
    public function __construct(
        public readonly JsonLdBuildProgress $progress,
        public readonly ObjectIdentityKeys $identityKeys,
        public readonly AntlersTemplateReferences $templateReferences,
        public readonly TermsLikeBlueprintFields $termsFields,
        public readonly TermSlugHydrator $termSlugs,
        public readonly TermsLikeAugmentHydrator $termsAugment,
        public readonly EntriesFieldHydrator $entriesFields,
        public readonly AntlersContextBuilder $contextBuilder,
        public readonly PrimaryRelatedTaxonomyTerm $primaryTerm,
        public readonly EffectiveSchemaResolver $effectiveSchema,
        public readonly TemplateInstanceWatermarks $watermarks,
        public readonly JsonLdGraphInflater $inflater,
        public readonly PropertyValueResolver $propertyValues,
        public readonly CanonicalAtIdResolver $canonicalIds,
    ) {}

    /**
     * Wire the collaborators around the services the output service was constructed with.
     *
     * @param  Closure  $buildNode  `SchemaOutputService::schemaObjectEntryToNode()`
     * @param  Closure  $nodeIds  `SchemaOutputService::entryIdToNodeId()`
     * @param  (Closure(object): object)|null  $decorate  Receives each collaborator as it is built and returns the one to wire in; a test passes a partial mock here
     */
    public static function make(
        SchemaJsonLdAtIdDeduplication $jsonLdAtIdDeduplication,
        SchemaJsonLdSchemaObjectEmissionCoordinator $schemaObjectEmissionCoordinator,
        JsonLdCompositionProfiler $jsonLdCompositionProfiler,
        Closure $buildNode,
        Closure $nodeIds,
        ?Closure $decorate = null,
    ): self {
        $progress = self::wrap($decorate, new JsonLdBuildProgress);
        $identityKeys = self::wrap($decorate, new ObjectIdentityKeys);
        $templateReferences = self::wrap($decorate, new AntlersTemplateReferences);
        $termsFields = self::wrap($decorate, new TermsLikeBlueprintFields($identityKeys));
        $termSlugs = self::wrap($decorate, new TermSlugHydrator);
        $termsAugment = self::wrap($decorate, new TermsLikeAugmentHydrator($jsonLdCompositionProfiler, $progress, $identityKeys, $templateReferences, $termsFields, $termSlugs));
        $entriesFields = self::wrap($decorate, new EntriesFieldHydrator($identityKeys, $templateReferences));
        $contextBuilder = self::wrap($decorate, new AntlersContextBuilder($identityKeys));
        $primaryTerm = self::wrap($decorate, new PrimaryRelatedTaxonomyTerm($contextBuilder));
        $effectiveSchema = self::wrap($decorate, new EffectiveSchemaResolver);
        $watermarks = self::wrap($decorate, new TemplateInstanceWatermarks);
        $inflater = self::wrap($decorate, new JsonLdGraphInflater($jsonLdAtIdDeduplication, $watermarks, $buildNode));
        $propertyValues = self::wrap($decorate, new PropertyValueResolver($jsonLdAtIdDeduplication, $schemaObjectEmissionCoordinator, $jsonLdCompositionProfiler, $progress, $templateReferences, $termsFields, $termsAugment, $entriesFields, $contextBuilder, $primaryTerm, $effectiveSchema, $nodeIds, $buildNode));
        $canonicalIds = self::wrap($decorate, new CanonicalAtIdResolver($effectiveSchema, $watermarks, $propertyValues));

        return new self(
            progress: $progress,
            identityKeys: $identityKeys,
            templateReferences: $templateReferences,
            termsFields: $termsFields,
            termSlugs: $termSlugs,
            termsAugment: $termsAugment,
            entriesFields: $entriesFields,
            contextBuilder: $contextBuilder,
            primaryTerm: $primaryTerm,
            effectiveSchema: $effectiveSchema,
            watermarks: $watermarks,
            inflater: $inflater,
            propertyValues: $propertyValues,
            canonicalIds: $canonicalIds,
        );
    }

    /**
     * Pass a collaborator through the decorate hook, when there is one.
     *
     * @template T of object
     *
     * @param  (Closure(object): object)|null  $decorate
     * @param  T  $built
     * @return T
     */
    private static function wrap(?Closure $decorate, object $built): object
    {
        if (! $decorate instanceof Closure) {
            return $built;
        }

        $wrapped = $decorate($built);

        return $wrapped instanceof $built ? $wrapped : throw new LogicException(sprintf('The decorated collaborator is not a %s.', $built::class));
    }
}
