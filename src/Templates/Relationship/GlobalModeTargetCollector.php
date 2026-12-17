<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Facades\GlobalSet;

/**
 * Collects the targets of global mode: the targets a relationship field on a global set
 * points to.
 */
final class GlobalModeTargetCollector
{
    public function __construct(
        private readonly RelationshipValueReader $valueReader,
        private readonly RelationshipTargetNormalizer $targetNormalizer,
    ) {}

    /**
     * Collect target entities directly from a global set relationship field.
     *
     * @param  array<string, mixed>  $params  Tag parameters.
     * @return array<int, mixed> Resolved target entities.
     */
    public function collectTargetsForGlobalMode(array $params): array
    {
        // Read global set handle from parameters
        $globalHandleRaw = $params['global_handle'] ?? null;

        // Normalize global set handle to a non-empty string
        $globalHandle = \is_string($globalHandleRaw) ? trim($globalHandleRaw) : '';

        // Check if the global set handle is missing
        if ($globalHandle === '') {
            // Return an empty array to signal no global set handle was provided
            return [];
        }

        // Resolve relationship field handles from global_field parameter
        $globalHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'global_field'
        );

        // Check if no usable global field handles were provided
        if ($globalHandles === []) {
            // Return an empty array to signal no global field handles were provided
            return [];
        }

        // Resolve the global set by handle
        $globalSet = GlobalSet::findByHandle($globalHandle);

        // Check if the global set could not be resolved
        if ($globalSet === null) {
            // Return an empty array when the global set is not found
            return [];
        }

        // Resolve current-site variables for the global set
        $variables = $globalSet->inCurrentSite();

        // Read the first non-empty relationship value from global variables
        $rawTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
            $variables,
            $globalHandles
        );

        // Normalize the global relationship value into sequential items
        $items = $this->valueReader->normalizeRawToList($rawTargets);

        // Parse optional item limit from current_limit parameter
        $globalLimit = $this->valueReader->parseOptionalPositiveInt(
            $params['current_limit'] ?? null
        );

        // Check if a global item limit is configured
        if ($globalLimit !== null) {
            // Truncate the items list to the configured limit
            $items = \array_slice($items, 0, $globalLimit);
        }

        // Initialize the normalized targets list
        $targets = [];

        // Loop through each raw relationship item
        foreach ($items as $item) {
            // Normalize the item to any supported entity type
            $target = $this->targetNormalizer->normalizeToAnySupportedEntity(
                $item
            );

            // Check if normalization produced a supported entity
            if ($target !== null) {
                // Append normalized target to the results list
                $targets[] = $target;
            }

            // Unset loop-local variables to free memory
            unset(
                $item,
                $target
            );
        }

        // Unset method-local variables to free memory
        unset(
            $globalHandle,
            $globalHandleRaw,
            $globalHandles,
            $globalLimit,
            $globalSet,
            $items,
            $rawTargets,
            $variables
        );

        // Return normalized targets collected from the global set
        return $targets;
    }
}
