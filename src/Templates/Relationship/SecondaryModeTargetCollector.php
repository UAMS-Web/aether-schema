<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Facades\GlobalSet;

/**
 * Collects the targets of secondary mode: the targets of a relationship field on each direct
 * target.
 */
final class SecondaryModeTargetCollector
{
    public function __construct(
        private readonly RelationshipValueReader $valueReader,
        private readonly RelationshipTargetNormalizer $targetNormalizer,
        private readonly ReplicatorTargetExtractor $replicatorExtractor,
    ) {}

    /**
     * Collect target entities from secondary traversal mode.
     *
     * Reads first-hop relationship values from `current_field` on the Antlers
     * context, or from `global_field` on `global_handle` when that global set
     * handle is set. Normalizes each first-hop item to `secondary_context`,
     * then reads `secondary_field` entities from those normalized entities.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters.
     * @return array<int, mixed> Resolved nested target entities.
     */
    public function collectTargetsForSecondaryMode(
        array $context,
        array $params
    ): array {
        // Normalize the configured secondary context type
        $secondaryContext = $this->targetNormalizer->normalizeContextType(
            $params['secondary_context'] ?? null,
            ['globals', 'entries', 'assets', 'terms']
        );

        // Check whether secondary_context is missing or invalid
        if ($secondaryContext === null) {
            // Return an empty array to signal no usable secondary context was provided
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

        // Resolve direct/current field handles for secondary traversal
        $directHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'current_field'
        );

        // Resolve secondary field handles on secondary entities
        $secondaryHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'secondary_field',
        );

        // Read optional global set handle so the first hop can read a global field
        $globalHandleForFirstHopRaw = $params['global_handle'] ?? null;

        // Normalize global first-hop handle to null when missing or blank
        $globalHandleForFirstHop = \is_string($globalHandleForFirstHopRaw)
            ? trim($globalHandleForFirstHopRaw)
            : '';

        // Check if the global first-hop handle is empty after trimming
        if ($globalHandleForFirstHop === '') {
            // Treat empty global handle as unset
            $globalHandleForFirstHop = null;
        }

        // Resolve global-field handles for the first hop when a global set is configured
        $globalFirstHopHandles = $globalHandleForFirstHop !== null
            ? $this->valueReader->resolveFieldHandles(
                $params,
                'global_field'
            )
            : [];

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

        // Check whether the secondary field handle set is missing. With none, no entity
        // yields a target, so the result is empty anyway.
        // @pest-mutate-ignore: RemoveEarlyReturn
        if ($secondaryHandles === []) {
            // Return an empty array to signal no usable secondary field handles were provided
            return [];
        }

        // Check whether the first-hop field source is missing or invalid
        if ($globalHandleForFirstHop !== null) {
            // Check whether global first-hop field handles are missing
            if ($globalFirstHopHandles === []) {
                // Return an empty array when global_field is required but absent
                return [];
            }
        } elseif ($directHandles === []) {
            // Return an empty array when context current_field handles are missing
            return [];
        }

        // Normalize optional secondary context scope disambiguator (every
        // normalizer reads an empty scope as no scope)
        $secondaryScope = \is_string($params['secondary_scope'] ?? null)
            ? trim($params['secondary_scope'])
            : null;

        // Read optional scope for nested secondary_field items (falls back to secondary_scope)
        $nestedScopeRaw = \is_string($params['nested_scope'] ?? null)
            ? trim($params['nested_scope'])
            : null;

        // Check if the nested scope is an empty string
        if ($nestedScopeRaw === '') {
            // Treat empty string as no nested scope override
            $nestedScopeRaw = null;
        }

        // Resolve nested normalization scope (nested_scope overrides secondary_scope)
        $nestedNormalizationScope = $nestedScopeRaw ?? $secondaryScope;

        // Read direct/current mode limit for secondary entities
        $directLimit = $this->valueReader->parseOptionalPositiveInt(
            $params['current_limit'] ?? null
        );

        // Read the optional secondary field limit
        $secondaryLimit = $this->valueReader->parseOptionalPositiveInt($params['secondary_limit'] ?? null);

        // Read first-hop relationship value from a global set or from Antlers context
        if ($globalHandleForFirstHop !== null) {
            // Resolve the global set for the configured handle
            $globalSetForFirstHop = GlobalSet::findByHandle($globalHandleForFirstHop);

            // Check if the global set could not be resolved
            if ($globalSetForFirstHop === null) {
                // Unset locals before returning
                unset(
                    $currentReplicatorRelationshipHandles,
                    $directHandles,
                    $directLimit,
                    $globalFirstHopHandles,
                    $globalHandleForFirstHop,
                    $globalHandleForFirstHopRaw,
                    $isCurrentFieldReplicator,
                    $isSecondaryFieldReplicator,
                    $nestedNormalizationScope,
                    $nestedScopeRaw,
                    $secondaryContext,
                    $secondaryHandles,
                    $secondaryReplicatorRelationshipHandles,
                    $secondaryLimit,
                    $secondaryScope
                );

                // Return no targets when the global set is missing
                return [];
            }

            // Resolve current-site variables for the global set
            $globalVariablesForFirstHop = $globalSetForFirstHop->inCurrentSite();

            // Read the first non-empty global field value as secondary entity candidates
            $rawSecondaryEntities = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                $globalVariablesForFirstHop,
                $globalFirstHopHandles
            );

            // Unset global first-hop locals after reading the relationship value
            unset(
                $globalSetForFirstHop,
                $globalVariablesForFirstHop
            );
        } else {
            // Read secondary entities from current context direct/current field
            $rawSecondaryEntities = $this->valueReader->readFirstNonEmptyFieldValueFromContext(
                $context,
                $directHandles
            );
        }

        // Expand direct/current field into secondary entities list
        $secondaryItems = $isCurrentFieldReplicator
            ? $this->replicatorExtractor->extractReplicatorTargets(
                $rawSecondaryEntities,
                $currentReplicatorRelationshipHandles
            )
            : $this->valueReader->normalizeRawToList($rawSecondaryEntities);

        // ---
        // Apply direct/current limit to secondary entities
        // ---

        // Check if a direct/current limit is configured
        if ($directLimit !== null) {
            // Truncate the secondary items list to the direct/current limit
            $secondaryItems = \array_slice($secondaryItems, 0, $directLimit);
        }

        // Initialize final target entities
        $targets = [];

        // ---
        // Resolve each secondary entity and collect its related targets
        // ---

        // Loop through each secondary item
        foreach ($secondaryItems as $secondaryItem) {
            // Extract the relationship value from structured replicator rows (same shape as
            // extractReplicatorTargets: entity + optional template_context)
            $secondaryItemRaw = \is_array($secondaryItem) && \array_key_exists('entity', $secondaryItem)
                ? $secondaryItem['entity']
                : $secondaryItem;

            // Normalize the current item into the configured secondary context type
            $secondaryEntity = $this->targetNormalizer->normalizeToEntityByContextType(
                $secondaryItemRaw,
                $secondaryContext,
                $secondaryScope
            );

            // Check if the secondary entity is not null (i.e., unresolved)
            if ($secondaryEntity === null) {
                // Unset local variables to free memory
                unset(
                    $secondaryItem,
                    $secondaryItemRaw
                );

                // Skip to the next secondary item
                continue;
            }

            // Read the first non-empty secondary field value for this entity
            $rawNestedTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                $secondaryEntity,
                $secondaryHandles
            );

            // Expand secondary relationship value to a list of items
            $nestedItems = $isSecondaryFieldReplicator
                ? $this->replicatorExtractor->extractReplicatorTargets(
                    $rawNestedTargets,
                    $secondaryReplicatorRelationshipHandles
                )
                : $this->valueReader->normalizeRawToList($rawNestedTargets);

            // Check if a secondary limit is configured
            if ($secondaryLimit !== null) {
                // ---
                // Truncate the nested items list to the secondary limit (i.e., apply the optional
                // secondary limit)
                // ---
                $nestedItems = \array_slice($nestedItems, 0, $secondaryLimit);
            }

            // ---
            // Normalize nested items to supported entities
            // ---

            // Loop through each nested item
            foreach ($nestedItems as $nestedItem) {
                // Initialize optional template context overrides
                $targetTemplateContext = [];

                // Extract raw target entity from structured nested item when present
                $targetRaw = \is_array($nestedItem) && \array_key_exists('entity', $nestedItem)
                    ? $nestedItem['entity']
                    : $nestedItem;

                // ---
                // Extract template context overrides from structured nested item when present
                // ---

                // Check if the nested item is an array and has a template context key
                if (
                    \is_array($nestedItem)
                    && \is_array($nestedItem['template_context'] ?? null)
                ) {
                    // Merge template context overrides into computed entity context
                    $targetTemplateContext = $nestedItem['template_context'];
                }

                // Attempt to normalize nested relation item to an entity
                $target = $this->targetNormalizer->normalizeToAnySupportedEntity(
                    $targetRaw,
                    $nestedNormalizationScope
                );

                // Check if the target is not null (i.e., successfully normalized)
                if ($target !== null) {
                    // Append target payload with optional template context overrides
                    $targets[] = $targetTemplateContext !== []
                        ? [
                            'entity' => $target,
                            'template_context' => $targetTemplateContext,
                        ]
                        : $target;
                }

                // Unset local variables to free memory
                unset(
                    $nestedItem,
                    $targetRaw,
                    $target
                );
            }

            // Unset local variables to free memory
            unset(
                $nestedItems,
                $rawNestedTargets,
                $secondaryEntity,
                $secondaryItem,
                $secondaryItemRaw
            );
        }

        // Unset local variables to free memory
        unset(
            $currentReplicatorRelationshipHandles,
            $directHandles,
            $directLimit,
            $globalFirstHopHandles,
            $globalHandleForFirstHop,
            $globalHandleForFirstHopRaw,
            $isCurrentFieldReplicator,
            $isSecondaryFieldReplicator,
            $nestedNormalizationScope,
            $nestedScopeRaw,
            $rawSecondaryEntities,
            $secondaryContext,
            $secondaryHandles,
            $secondaryReplicatorRelationshipHandles,
            $secondaryItems,
            $secondaryLimit,
            $secondaryScope
        );

        // Return targets collected through secondary traversal
        return $targets;
    }
}
