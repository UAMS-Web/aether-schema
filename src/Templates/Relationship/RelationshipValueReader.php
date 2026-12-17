<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Collection;
use Statamic\Assets\Asset;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Fields\Value;
use Statamic\Globals\Variables;
use Statamic\Query\OrderedQueryBuilder;
use Statamic\Query\StatusQueryBuilder;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaTagFieldHandles;

/**
 * Reads and normalizes the raw values of relationship fields: field handle lists, the first
 * non-empty value on a context or an entity, list normalization, and tag parameter parsing.
 */
final class RelationshipValueReader
{
    /**
     * Resolve field handles from one tag parameter key.
     *
     * @param  array<string, mixed>  $params  Tag parameters.
     * @param  string  $fieldKey  Parameter key that stores `|`-separated handles.
     * @return array<int, string> Ordered field handles.
     */
    public function resolveFieldHandles(
        array $params,
        string $fieldKey
    ): array {
        // Read field parameter value by key
        $fieldRaw = $params[$fieldKey] ?? null;

        // Parse and return ordered field handles
        return SchemaTagFieldHandles::listFromParam($fieldRaw);
    }

    /**
     * Read the first non-empty field value from Antlers context.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<int, string>  $handles  Ordered field handles.
     * @return mixed First non-empty field value, or null.
     */
    public function readFirstNonEmptyFieldValueFromContext(
        array $context,
        array $handles
    ): mixed {
        // Attempt each handle in order and return first non-empty value
        foreach ($handles as $handle) {
            // Initialize the candidate field value
            $value = null;

            // Read from explicit `source_entry.{field}` (Statamic entry fields are not
            // visible to `data_get` on the entry object)
            if (str_starts_with($handle, 'source_entry.')) {
                $prefixedField = substr(
                    $handle,
                    \strlen('source_entry.')
                );

                // Check whether a non-empty field suffix and a source entry exist
                // The entity reader returns null for anything that is not an entity.
                // @pest-mutate-ignore: InstanceOfToTrue
                if (
                    $prefixedField !== ''
                    && ($context['source_entry'] ?? null) instanceof EntryContract
                ) {
                    // Read the field from the source entry
                    $value = $this->readFirstNonEmptyFieldValueFromEntity(
                        $context['source_entry'],
                        [
                            $prefixedField,
                        ]
                    );
                }

                // Unset loop-local variables to free memory
                unset($prefixedField);
            } elseif (str_starts_with($handle, 'replicator_row.')) {
                // Read from `replicator_row.{field}` on the current row payload map
                $prefixedField = substr(
                    $handle,
                    \strlen('replicator_row.')
                );
                $rowPayload = $context['replicator_row'] ?? null;

                // Check whether the row payload is an array and the field suffix is non-empty
                if (
                    $prefixedField !== ''
                    && \is_array($rowPayload)
                ) {
                    // Resolve nested field values using the same rules as top-level context
                    /** @var array<string, mixed> $rowPayload */
                    $value = $this->readFirstNonEmptyFieldValueFromContext(
                        $rowPayload,
                        [
                            $prefixedField,
                        ]
                    );
                }

                // Unset loop-local variables to free memory
                unset(
                    $prefixedField,
                    $rowPayload
                );
            } else {
                // Read this field value from context using dot notation when present
                $value = data_get(
                    $context,
                    $handle
                );
            }

            // Check if the value is an instance of Statamic Value
            if ($value instanceof Value) {
                // Unwrap the Statamic Value wrapper
                $value = $value->value();
            }

            // Check if the value is not empty for relationship purposes
            if (! $this->isEmptyRelationshipValue($value)) {
                // Return the value immediately
                return $value;
            }

            // Unset local variables to free memory
            unset(
                $handle,
                $value
            );
        }

        // Return null when no handle yields a value
        return null;
    }

    /**
     * Read the first non-empty field value from a supported entity.
     *
     * @param  mixed  $entity  Supported entity object.
     * @param  array<int, string>  $handles  Ordered field handles.
     * @return mixed First non-empty field value, or null.
     */
    public function readFirstNonEmptyFieldValueFromEntity(
        mixed $entity,
        array $handles
    ): mixed {
        // Attempt each handle in order
        foreach ($handles as $handle) {
            // Initialize field value as null
            $value = null;

            // ---
            // Attempt to read from entries
            // ---

            // Check if the entity is an entry (an EntryModel included; use
            // is_callable so Mockery and magic dispatch still resolve `value`)
            if (
                $entity instanceof EntryContract
                && \is_callable([$entity, 'value'])
            ) {
                // Read the field value from the entry
                $value = $entity->value($handle);
            }

            // ---
            // Attempt to read from localized terms
            // ---

            // Check if the entity is an instance of LocalizedTerm
            if ($entity instanceof LocalizedTerm) {
                $localizedTerm = $entity;
                // Read the field value from the localized term
                $value = $localizedTerm->value($handle);
            }

            // ---
            // Attempt to read from taxonomy terms
            // ---

            // Check if the entity is an instance of TaxonomyTerm
            if ($entity instanceof TaxonomyTerm) {
                /** @var LocalizedTerm $defaultLocaleTerm */
                $defaultLocaleTerm = $entity->inDefaultLocale();
                // Read the field value from the taxonomy term
                $value = $defaultLocaleTerm->value($handle);
            }

            // ---
            // Attempt to read from globals variables
            // ---

            // Check if the entity is an instance of Variables
            if ($entity instanceof Variables) {
                $variables = $entity;
                // Read the field value from the globals variables
                $value = $variables->get($handle);
            }

            // ---
            // Attempt to read from assets data
            // ---

            // Check if the entity is an instance of Asset
            if ($entity instanceof Asset) {
                /** @var Collection<string, mixed> $assetData */
                $assetData = $entity->data();
                // Read the field value from the asset data
                $value = $assetData->get($handle);
            }

            // Check if the value is an instance of Statamic Value
            if ($value instanceof Value) {
                // Unwrap the Statamic Value wrapper
                $value = $value->value();
            }

            // Check if the value is not empty for relationship purposes
            if (! $this->isEmptyRelationshipValue($value)) {
                // Return the value immediately
                return $value;
            }

            // Unset local variables to free memory
            unset(
                $handle,
                $value
            );
        }

        // Return null when no handle yields value
        return null;
    }

    /**
     * Normalize raw relationship value into a list of items.
     *
     * @param  mixed  $raw  Raw relationship field value.
     * @return array<int, mixed> Sequential relationship items.
     */
    public function normalizeRawToList(
        mixed $raw
    ): array {
        // Check if the raw value is an instance of Statamic Value
        if ($raw instanceof Value) {
            // Unwrap the Statamic Value wrapper
            $raw = $raw->value();
        }

        // Check if the raw value is empty for relationship purposes
        if ($this->isEmptyRelationshipValue($raw)) {
            // Return an empty array (i.e., empty list)
            return [];
        }

        // ---
        // Materialize a query builder to a plain PHP array of items. An augmented
        // `entries` field is a StatusQueryBuilder (published entries only), which
        // is what a term's subject_matter field became; wrapping it as one item
        // would resolve to nothing
        // ---
        if (
            $raw instanceof OrderedQueryBuilder
            || $raw instanceof StatusQueryBuilder
        ) {
            /** @var Collection<array-key, mixed> $orderedResults */
            $orderedResults = $raw->get();
            $raw = $orderedResults->all();
        }

        // Check if the raw value is an instance of Collection
        if ($raw instanceof Collection) {
            // Convert the Collection to a zero-indexed array of items (i.e., plain PHP array)
            $raw = $raw->values()->all();
        }

        // Check if the raw value is not an array (i.e., single scalar/object item)
        if (! \is_array($raw)) {
            // Wrap the single scalar/object item into a list
            $raw = [$raw];
        }

        // Return re-indexed list
        return array_values($raw);
    }

    /**
     * Check whether a relationship value should be treated as empty.
     *
     * @param  mixed  $value  Raw value.
     * @return bool True when value is empty for relationship purposes.
     */
    public function isEmptyRelationshipValue(
        mixed $value
    ): bool {
        // Check if the value is null or an empty string
        if (
            $value === null
            || $value === ''
        ) {
            // Return true (i.e., treat null and empty strings as empty)
            return true;
        }

        // Check if the value is an empty array
        if ($value === []) {
            // Return true (i.e., treat empty arrays as empty)
            return true;
        }

        // Check if the value is an instance of Collection
        if ($value instanceof Collection) {
            // Check if the Collection is empty
            // Return false (i.e., treat non-empty collections as non-empty)
            // Return true (i.e., treat empty collections as empty)
            return $value->isEmpty();
        }

        // Treat all other values as non-empty
        return false;
    }

    /**
     * Parse a flexible boolean parameter value.
     *
     * Accepts true-ish values: true, 1, "1", "true", "yes", "on".
     *
     * @param  mixed  $value  Raw parameter value.
     * @return bool Parsed boolean value.
     */
    public function parseBooleanParam(mixed $value): bool
    {
        // Check for native boolean input
        if (\is_bool($value)) {
            // Return native boolean value
            return $value;
        }

        // Check for native integer input
        if (\is_int($value)) {
            // Return true only for non-zero integers
            return $value !== 0;
        }

        // Check for string input
        if (\is_string($value)) {
            // Normalize string value for matching
            $normalized = strtolower(trim($value));

            // Check if normalized value is in truthy list
            if (\in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                // Return true for known truthy strings
                return true;
            }
        }

        // Return false for unsupported or false-ish inputs
        return false;
    }

    /**
     * Parse a positive integer parameter value.
     *
     * @param  mixed  $value  Raw value.
     * @return int|null Positive integer or null.
     */
    public function parseOptionalPositiveInt(
        mixed $value
    ): ?int {
        // Check if the value is an integer
        if (\is_int($value)) {
            // Return the value if it is a strictly positive integer
            return $value > 0 ? $value : null;
        }

        // Check if the value is a string and is a digit-only string
        if (\is_string($value) && ctype_digit($value)) {
            // Convert the value to an integer
            $parsed = (int) $value;

            // Return the integer if it is a strictly positive integer
            return $parsed > 0 ? $parsed : null;
        }

        // Return null for null, the empty string and other unsupported values
        return null;
    }
}
