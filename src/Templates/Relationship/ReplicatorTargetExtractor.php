<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Fields\Value;

/**
 * Extracts relationship targets from replicator rows, skipping disabled rows and reading
 * external URLs that carry a canonical identity.
 */
final class ReplicatorTargetExtractor
{
    public function __construct(
        private readonly RelationshipValueReader $valueReader,
    ) {}

    /**
     * Extract replicator relationship items with row-level template context.
     *
     * @param  mixed  $rawRows  Raw replicator value.
     * @param  array<int, string>  $relationshipHandles  Relationship field handles in each row value.
     * @return array<int, mixed> List of structured targets with entity + template context.
     */
    public function extractReplicatorTargets(
        mixed $rawRows,
        array $relationshipHandles
    ): array {
        // Normalize raw replicator value to a sequential rows list
        $rows = $this->valueReader->normalizeRawToList($rawRows);

        // ---
        // When no relationship subfield is configured, emit one schema target per enabled
        // row using replicator_row* template context and the row `url` for canonical @id when
        // it is a valid absolute URL (e.g., embedded YouTube/Vimeo segments).
        // ---

        // Check if the relationship handles are empty
        if ($relationshipHandles === []) {
            // Initialize structured targets for row-only replicator fields
            $targets = [];

            // Loop through each replicator row with index
            foreach ($rows as $rowIndex => $row) {
                // Skip non-array row payloads
                if (! \is_array($row)) {
                    unset(
                        $row,
                        $rowIndex
                    );

                    continue;
                }

                // Skip disabled replicator rows
                /** @var array<string, mixed> $row */
                if (! $this->isReplicatorRowEnabled($row)) {
                    unset(
                        $row,
                        $rowIndex
                    );

                    continue;
                }

                // Extract replicator row value payload from nested or flat row shape
                /** @var array<string, mixed> $rowValue */
                $rowValue = \is_array($row['value'] ?? null)
                    ? $row['value']
                    : $this->extractFlatReplicatorRowValue($row);

                // Resolve optional canonical identity URL from the row payload
                $urlEntity = $this->resolveExternalUrlFromRowValuePayloadForCanonicalIdentity(
                    $rowValue
                );

                // Build row-level template context payload
                $rowTemplateContext = [
                    'replicator_row' => $rowValue,
                    'replicator_row_id' => $row['_id'] ?? ($row['id'] ?? null),
                    'replicator_row_index' => $rowIndex,
                    'replicator_row_position' => $rowIndex + 1,
                    'replicator_row_type' => $row['type'] ?? null,
                ];

                // Append structured target with optional URL entity for @id merging
                $targets[] = [
                    'entity' => $urlEntity,
                    'template_context' => $rowTemplateContext,
                ];

                // Unset loop-local variables to free memory
                unset(
                    $row,
                    $rowIndex,
                    $rowTemplateContext,
                    $rowValue,
                    $urlEntity
                );
            }

            // Unset method-local variables to free memory
            unset(
                $rawRows,
                $relationshipHandles,
                $rows
            );

            // Return structured replicator targets without relationship extraction
            return $targets;
        }

        // Initialize extracted targets list
        $targets = [];

        // Loop through each replicator row with index
        foreach ($rows as $rowIndex => $row) {
            // Check if row is not an array payload
            if (! \is_array($row)) {
                // Skip to the next row
                continue;
            }

            // Skip disabled replicator rows
            /** @var array<string, mixed> $row */
            if (! $this->isReplicatorRowEnabled($row)) {
                // Skip to the next row
                continue;
            }

            // Extract replicator row value payload from nested or flat row shape
            /** @var array<string, mixed> $rowValue */
            $rowValue = \is_array($row['value'] ?? null)
                ? $row['value']
                : $this->extractFlatReplicatorRowValue($row);

            // Read first non-empty relationship value in row payload
            $rowRelationshipValue = $this->valueReader->readFirstNonEmptyFieldValueFromContext(
                $rowValue,
                $relationshipHandles
            );

            // Normalize row relationship value to a list of candidate entities
            $relationshipItems = $this->valueReader->normalizeRawToList($rowRelationshipValue);

            // Build row-level template context payload
            $rowTemplateContext = [
                'replicator_row' => $rowValue,
                'replicator_row_id' => $row['_id'] ?? ($row['id'] ?? null),
                'replicator_row_index' => $rowIndex,
                'replicator_row_position' => $rowIndex + 1,
                'replicator_row_type' => $row['type'] ?? null,
            ];

            // Loop through each relationship item from this row
            foreach ($relationshipItems as $relationshipItem) {
                // Append structured target with entity and row template context
                $targets[] = [
                    'entity' => $relationshipItem,
                    'template_context' => $rowTemplateContext,
                ];

                // Unset loop-local variables to free memory
                unset($relationshipItem);
            }

            // Unset loop-local variables to free memory
            unset(
                $relationshipItems,
                $row,
                $rowIndex,
                $rowRelationshipValue,
                $rowTemplateContext,
                $rowValue
            );
        }

        // Unset method-local variables to free memory
        unset(
            $rawRows,
            $relationshipHandles,
            $rows
        );

        // Return structured replicator targets
        return $targets;
    }

    /**
     * Determine whether a replicator row should be processed.
     *
     * @param  array<string, mixed>  $row  Replicator row payload.
     * @return bool True when row is enabled or no enabled flag exists.
     */
    private function isReplicatorRowEnabled(array $row): bool
    {
        // Check whether the row has no enabled key
        if (! \array_key_exists('enabled', $row)) {
            // Return true when enabled flag is absent
            return true;
        }

        // Parse the row enabled flag with flexible boolean handling
        return $this->valueReader->parseBooleanParam($row['enabled']);
    }

    /**
     * Extract a flat replicator row value payload.
     *
     * Some entries store row fields at the row root (`file`, `title_override`, etc.)
     * instead of under `value`.
     *
     * @param  array<string, mixed>  $row  Replicator row payload.
     * @return array<string, mixed> Row value payload.
     */
    private function extractFlatReplicatorRowValue(array $row): array
    {
        // Initialize flat row value payload
        $rowValue = $row;

        // Remove row metadata keys not considered value fields
        unset(
            $rowValue['type'],
            $rowValue['enabled'],
            $rowValue['_id']
        );

        // Return flat row value payload
        return $rowValue;
    }

    /**
     * Read a validated HTTP(S) URL from a replicator row value map for JSON-LD @id merging.
     *
     * @param  array<string, mixed>  $rowValue  Row field payload (e.g. `title`, `url`).
     * @return string|null Trimmed absolute URL, or null when missing or invalid.
     */
    private function resolveExternalUrlFromRowValuePayloadForCanonicalIdentity(
        array $rowValue
    ): ?string {
        // Check whether the row defines a `url` field
        if (! \array_key_exists('url', $rowValue)) {
            // Return null to signal no URL is available
            return null;
        }

        // Read the raw url value from the row payload
        $rawUrl = $rowValue['url'];

        // ---
        // Unwrap Statamic field values to their native payload
        // ---

        // Check if the raw URL is an instance of Statamic Value
        if ($rawUrl instanceof Value) {
            // Unwrap the Statamic Value wrapper
            $rawUrl = $rawUrl->value();
        }

        // ---
        // Normalize the candidate to a trimmed string when scalar
        // ---

        // Check if the raw URL is a scalar (a string included)
        if (\is_scalar($rawUrl)) {
            // Cast the raw URL to a string and trim it to a candidate string
            $candidate = trim((string) $rawUrl);
        } else {
            // Unset local variables to free memory
            unset(
                $rawUrl
            );

            // Return null to signal no URL is available
            return null;
        }

        // ---
        // Reject empty or non-URL strings
        // ---

        // Check if the candidate is not a valid URL (the empty string is not one)
        if (
            filter_var(
                $candidate,
                FILTER_VALIDATE_URL
            ) === false
        ) {
            // Unset local variables to free memory
            unset(
                $rawUrl
            );

            // Return null to signal no valid URL is available
            return null;
        }

        // Unset local variables to free memory
        unset(
            $rawUrl
        );

        // Return the candidate URL
        return $candidate;
    }
}
