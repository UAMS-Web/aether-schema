<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Taxonomies\Term as TaxonomyTerm;

/**
 * Collects the targets of tertiary mode: the targets of a relationship field on each
 * secondary target.
 */
final class TertiaryModeTargetCollector
{
    public function __construct(
        private readonly RelationshipValueReader $valueReader,
        private readonly RelationshipTargetNormalizer $targetNormalizer,
        private readonly ReplicatorTargetExtractor $replicatorExtractor,
    ) {}

    /**
     * Collect targets through two hops after the secondary entity (e.g. asset
     * `series` term, then that term's `about` subject_matter terms).
     *
     * Parameters mirror secondary mode, plus:
     * - `tertiary_field`: field handle(s) on the middle term (`|`-separated)
     * - `intermediate_scope`: taxonomy handle(s) for normalizing `secondary_field`
     *   values on the secondary entity when they are term refs; pipe-separated
     *   values try each taxonomy (e.g. `audio_series|video_series`)
     * - `tertiary_field_replicator` / `tertiary_field_replicator_relationship_field`:
     *   same meaning as secondary_* for the innermost field
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters.
     * @return array<int, mixed> Resolved innermost target entities.
     */
    public function collectTargetsForTertiaryMode(
        array $context,
        array $params
    ): array {
        // Normalize the configured secondary context type
        $secondaryContext = $this->targetNormalizer->normalizeContextType(
            $params['secondary_context'] ?? null,
            [
                'globals',
                'entries',
                'assets',
                'terms',
            ]
        );

        // Return no targets when secondary_context is invalid
        if ($secondaryContext === null) {
            return [];
        }

        // Read whether current_field should be treated as a replicator field
        $isCurrentFieldReplicator = $this->valueReader->parseBooleanParam(
            $params['current_field_replicator'] ?? null
        );

        // Read whether secondary_field should be treated as a replicator field
        $isSecondaryFieldReplicator = $this->valueReader->parseBooleanParam(
            $params['secondary_field_replicator'] ?? null
        );

        // Read whether tertiary_field should be treated as a replicator field
        $isTertiaryFieldReplicator = $this->valueReader->parseBooleanParam(
            $params['tertiary_field_replicator'] ?? null
        );

        // Resolve direct/current field handles for the first hop
        $directHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'current_field'
        );

        // Resolve field handles read from each secondary entity (e.g. asset `series`)
        $secondaryHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'secondary_field',
        );

        // Resolve field handles read from each middle taxonomy term (e.g. `about`)
        $tertiaryHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'tertiary_field'
        );

        // Resolve replicator relationship field handles for current_field
        $currentReplicatorRelationshipHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'current_field_replicator_relationship_field'
        );

        // Resolve replicator relationship field handles for secondary_field
        $secondaryReplicatorRelationshipHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'secondary_field_replicator_relationship_field'
        );

        // Resolve replicator relationship field handles for tertiary_field
        $tertiaryReplicatorRelationshipHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'tertiary_field_replicator_relationship_field'
        );

        // ---
        // Return no targets when a required field handle set is missing. With any hop's
        // handles empty, nothing is read on that hop, so the result is empty anyway.
        // ---

        // @pest-mutate-ignore: RemoveEarlyReturn
        if ($directHandles === []) {
            return [];
        }

        // @pest-mutate-ignore: RemoveEarlyReturn
        if ($secondaryHandles === []) {
            return [];
        }

        // @pest-mutate-ignore: RemoveEarlyReturn
        if ($tertiaryHandles === []) {
            return [];
        }

        // Normalize optional secondary context scope (e.g. asset container); every
        // normalizer reads an empty scope as no scope
        $secondaryScope = \is_string($params['secondary_scope'] ?? null)
            ? trim($params['secondary_scope'])
            : null;

        // Normalize optional scope for middle hop term resolution (empty reads as none)
        $intermediateScopeRaw = \is_string($params['intermediate_scope'] ?? null)
            ? trim($params['intermediate_scope'])
            : null;

        // Read optional nested_scope for the innermost relationship items
        $nestedScopeRaw = \is_string($params['nested_scope'] ?? null)
            ? trim($params['nested_scope'])
            : null;

        // Treat empty nested scope as unset
        if ($nestedScopeRaw === '') {
            $nestedScopeRaw = null;
        }

        // Resolve final item normalization scope (same rule as secondary mode)
        $finalNormalizationScope = $nestedScopeRaw ?? $secondaryScope;

        // Read optional limit for secondary entities (first expanded hop)
        $directLimit = $this->valueReader->parseOptionalPositiveInt(
            $params['current_limit'] ?? null
        );

        // Read optional limit for items read from secondary_field per entity
        $secondaryLimit = $this->valueReader->parseOptionalPositiveInt(
            $params['secondary_limit'] ?? null
        );

        // Read secondary entities from the Antlers context
        $rawSecondaryEntities = $this->valueReader->readFirstNonEmptyFieldValueFromContext(
            $context,
            $directHandles
        );

        // Expand current_field into secondary entity candidates
        $secondaryItems = $isCurrentFieldReplicator
            ? $this->replicatorExtractor->extractReplicatorTargets(
                $rawSecondaryEntities,
                $currentReplicatorRelationshipHandles
            )
            : $this->valueReader->normalizeRawToList($rawSecondaryEntities);

        // Truncate secondary entity list when a direct limit is configured
        if ($directLimit !== null) {
            $secondaryItems = \array_slice(
                $secondaryItems,
                0,
                $directLimit
            );
        }

        // Initialize collected innermost targets
        $targets = [];

        // Walk each secondary entity candidate
        foreach ($secondaryItems as $secondaryItem) {
            // Extract raw entity from structured replicator payloads
            $secondaryItemRaw = \is_array($secondaryItem) && \array_key_exists(
                'entity',
                $secondaryItem
            )
                ? $secondaryItem['entity']
                : $secondaryItem;

            // Normalize into the configured secondary context type
            $secondaryEntity = $this->targetNormalizer->normalizeToEntityByContextType(
                $secondaryItemRaw,
                $secondaryContext,
                $secondaryScope
            );

            // Skip unresolved secondary entities
            if ($secondaryEntity === null) {
                unset(
                    $secondaryItem,
                    $secondaryItemRaw
                );

                continue;
            }

            // Read middle-hop field from the secondary entity (e.g. series)
            $rawMiddleTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                $secondaryEntity,
                $secondaryHandles
            );

            // Expand middle field values to a list
            $middleItems = $isSecondaryFieldReplicator
                ? $this->replicatorExtractor->extractReplicatorTargets(
                    $rawMiddleTargets,
                    $secondaryReplicatorRelationshipHandles
                )
                : $this->valueReader->normalizeRawToList($rawMiddleTargets);

            // Truncate middle items when a secondary limit is configured
            if ($secondaryLimit !== null) {
                $middleItems = \array_slice(
                    $middleItems,
                    0,
                    $secondaryLimit
                );
            }

            // Walk each middle item (expected to resolve to a taxonomy term)
            foreach ($middleItems as $middleItem) {
                // Extract raw middle entity from structured payloads
                $middleItemRaw = \is_array($middleItem) && \array_key_exists(
                    'entity',
                    $middleItem
                )
                    ? $middleItem['entity']
                    : $middleItem;

                // Normalize the middle item to a taxonomy term
                $middleTerm = $this->targetNormalizer->normalizeToTerm(
                    $middleItemRaw,
                    $intermediateScopeRaw
                );

                // Skip items that do not resolve to a term
                // A middle item that is not a term has no fields to read, so it yields no targets
                // either way.
                // @pest-mutate-ignore: InstanceOfToTrue
                if (! $middleTerm instanceof TaxonomyTerm) {
                    unset(
                        $middleItem,
                        $middleItemRaw,
                        $middleTerm
                    );

                    continue;
                }

                // Read the innermost field from the middle term
                $rawInnermostTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                    $middleTerm,
                    $tertiaryHandles
                );

                // Expand innermost field to a list
                $innermostItems = $isTertiaryFieldReplicator
                    ? $this->replicatorExtractor->extractReplicatorTargets(
                        $rawInnermostTargets,
                        $tertiaryReplicatorRelationshipHandles
                    )
                    : $this->valueReader->normalizeRawToList($rawInnermostTargets);

                // Normalize each innermost item to a supported entity
                foreach ($innermostItems as $innermostItem) {
                    // Initialize optional template context overrides
                    $targetTemplateContext = [];

                    // Extract raw target from structured replicator payloads
                    $targetRaw = \is_array($innermostItem) && \array_key_exists(
                        'entity',
                        $innermostItem
                    )
                        ? $innermostItem['entity']
                        : $innermostItem;

                    // Merge template context overrides when present
                    if (
                        \is_array($innermostItem)
                        && \is_array($innermostItem['template_context'] ?? null)
                    ) {
                        $targetTemplateContext = $innermostItem['template_context'];
                    }

                    // Normalize the innermost relationship item
                    $target = $this->targetNormalizer->normalizeToAnySupportedEntity(
                        $targetRaw,
                        $finalNormalizationScope
                    );

                    // Append resolved targets
                    if ($target !== null) {
                        $targets[] = $targetTemplateContext !== []
                            ? [
                                'entity' => $target,
                                'template_context' => $targetTemplateContext,
                            ]
                            : $target;
                    }

                    unset(
                        $innermostItem,
                        $target,
                        $targetRaw,
                        $targetTemplateContext
                    );
                }

                unset(
                    $middleItem,
                    $middleItemRaw,
                    $middleTerm,
                    $innermostItems,
                    $rawInnermostTargets
                );
            }

            unset(
                $middleItems,
                $rawMiddleTargets,
                $secondaryEntity,
                $secondaryItem,
                $secondaryItemRaw
            );
        }

        // Unset method-local variables to free memory
        unset(
            $currentReplicatorRelationshipHandles,
            $directHandles,
            $directLimit,
            $finalNormalizationScope,
            $intermediateScopeRaw,
            $isCurrentFieldReplicator,
            $isSecondaryFieldReplicator,
            $isTertiaryFieldReplicator,
            $nestedScopeRaw,
            $rawSecondaryEntities,
            $secondaryContext,
            $secondaryHandles,
            $secondaryItems,
            $secondaryLimit,
            $secondaryReplicatorRelationshipHandles,
            $secondaryScope,
            $tertiaryHandles,
            $tertiaryReplicatorRelationshipHandles
        );

        // Return targets collected through tertiary traversal
        return $targets;
    }
}
