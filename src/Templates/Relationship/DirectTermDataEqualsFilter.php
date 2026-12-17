<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Collection;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Term;
use Statamic\Fields\Value;

/**
 * Applies the direct mode optional filter: when both `direct_term_data_equals_field`
 * and `direct_term_data_equals_value` are non-empty strings, only taxonomy term
 * targets whose default-locale data for that field equals the value (after
 * trimming) are kept; non-term targets are dropped. Field handles may use
 * dot notation for nested group data (for example `ctdl.ceterms_type`).
 * When the field targets `ctdl.ceterms_credential_type` (or ends with
 * `.ceterms_credential_type`), terms must also have `ctdl.ceterms_type`
 * equal to `Credential` before the subtype comparison applies.
 */
final class DirectTermDataEqualsFilter
{
    /** Term field that holds a credential's CTDL type */
    private const string CTDL_CETERMS_TYPE_FIELD = 'ctdl.ceterms_type';

    /** Value of that field for a credential */
    private const string CTDL_CETERMS_TYPE_VALUE_CREDENTIAL = 'Credential';

    /** Term field that holds the kind of credential */
    private const string CTDL_CREDENTIAL_TYPE_FIELD = 'ctdl.ceterms_credential_type';

    public function __construct(
        private readonly RelationshipTargetNormalizer $targetNormalizer,
    ) {}

    /**
     * Keep direct-mode targets that are taxonomy terms with a matching data field value.
     *
     * @param  array<int, mixed>  $targets  Resolved targets from direct mode.
     * @param  array<string, mixed>  $params  Tag parameters.
     * @return array<int, mixed> Filtered targets.
     */
    public function applyDirectTermDataEqualsFilter(
        array $targets,
        array $params
    ): array {
        // Read optional field handle for term data comparison
        $fieldRaw = $params['direct_term_data_equals_field'] ?? null;

        // Read optional expected string value for term data comparison
        $valueRaw = $params['direct_term_data_equals_value'] ?? null;

        // Return targets unchanged when the field handle is missing or not a non-empty string
        if (! \is_string($fieldRaw) || trim($fieldRaw) === '') {
            unset(
                $fieldRaw,
                $valueRaw
            );

            return $targets;
        }

        // Return targets unchanged when the expected value is not a string
        if (! \is_string($valueRaw)) {
            unset(
                $fieldRaw,
                $valueRaw
            );

            return $targets;
        }

        // Normalize field handle and expected value for comparison
        $field = trim($fieldRaw);
        $expected = trim($valueRaw);
        unset(
            $fieldRaw,
            $valueRaw
        );

        // Initialize the filtered target list
        $filtered = [];

        // Walk each direct-mode target
        foreach ($targets as $target) {
            // Normalize the target payload to entity plus optional template context
            $resolved = $this->targetNormalizer->normalizeResolvedTarget($target);

            // Read the entity from the normalized payload
            $entity = $resolved['entity'];

            // Subtypes (`ceterms_credential_type`, etc.) only apply when CTDL root is Credential
            if (
                $this->directTermDataEqualsComparesCtdlCredentialSubtype($field)
                && ! $this->taxonomyTermDefaultLocaleDataEquals(
                    $entity,
                    self::CTDL_CETERMS_TYPE_FIELD,
                    self::CTDL_CETERMS_TYPE_VALUE_CREDENTIAL
                )
            ) {
                unset(
                    $entity,
                    $resolved
                );

                continue;
            }

            // Append the target when the entity is a term with a matching field value
            if ($this->taxonomyTermDefaultLocaleDataEquals(
                $entity,
                $field,
                $expected
            )) {
                $filtered[] = $target;
            }

            // Release per-iteration references
            unset(
                $entity,
                $resolved
            );
        }

        // Release filter parameter copies
        unset(
            $field,
            $expected
        );

        // Return the filtered targets list
        return $filtered;
    }

    /**
     * Whether the direct-mode filter compares a CTDL credential subtype field (`ceterms_credential_type`).
     */
    private function directTermDataEqualsComparesCtdlCredentialSubtype(string $field): bool
    {
        // Match full dotted path (`ctdl.ceterms_credential_type`) used by schema tags / Blueprints,
        // and allow nested paths that end with the subtype key.
        return $field === self::CTDL_CREDENTIAL_TYPE_FIELD
            || str_ends_with(
                $field,
                '.ceterms_credential_type'
            );
    }

    /**
     * Check whether a taxonomy term's default-locale field equals the expected string.
     *
     * @param  mixed  $entity  Target entity (term or localized term).
     * @param  string  $field  Term data field handle or dotted path (for example
     *                         `ctdl.ceterms_type`).
     * @param  string  $expected  Expected value after trimming.
     */
    private function taxonomyTermDefaultLocaleDataEquals(
        mixed $entity,
        string $field,
        string $expected
    ): bool {
        // Use default-locale data for taxonomy term roots (accept contract for
        // unit-test doubles); a localized term is a term contract with
        // inDefaultLocale() too
        if (
            $entity instanceof TermContract
            && method_exists($entity, 'inDefaultLocale')
        ) {
            /** @var mixed $localized */
            $localized = $entity->inDefaultLocale();
        } else {
            // Reject non-term entities for this comparison
            return false;
        }

        if (! \is_object($localized)) {
            unset($localized);

            return false;
        }

        // Read raw field value (supports dotted paths into nested group fields;
        // a leaf Statamic Value comes back unwrapped)
        $raw = $this->getLocalizedTermDataValueByFieldPath(
            $localized,
            $field
        );

        // Coerce scalar field values to trimmed string form
        $actual = \is_scalar($raw) ? trim((string) $raw) : '';
        unset(
            $localized,
            $raw
        );

        // Compare normalized strings
        return $actual === $expected;
    }

    /**
     * Read a value from default-locale term data by handle or dotted path.
     *
     * Unwraps Statamic Value and Collection wrappers while walking segments so
     * nested blueprint groups (for example `ctdl.ceterms_type`) resolve.
     *
     * @param  mixed  $localized  Localized term accessor (or a term-like accessor).
     * @param  string  $field  Single handle or dot-separated path.
     * @return mixed Raw leaf value, or null when the path is missing.
     */
    private function getLocalizedTermDataValueByFieldPath(
        mixed $localized,
        string $field
    ): mixed {
        if (! \is_object($localized) || ! method_exists($localized, 'data')) {
            return null;
        }

        // Initialize traversal at the root default-locale data map
        /** @var Collection<array-key, mixed> $localizedData */
        $localizedData = $localized->data();
        $cursor = $localizedData->all();

        // Split the field into dot-separated segments for nested access
        $segments = explode(
            '.',
            $field
        );

        // Walk each segment, unwrapping wrappers before descending
        foreach ($segments as $segment) {
            // Unwrap Statamic Value at the current depth so children are reachable
            if ($cursor instanceof Value) {
                $cursor = $cursor->value();
            }

            // Normalize collections to plain arrays for key-based descent
            if ($cursor instanceof Collection) {
                $cursor = $cursor->all();
            }

            // Stop when the path cannot continue (missing or non-container). A cursor that
            // is not a container fails the descent below, which also returns null.
            // @pest-mutate-ignore: RemoveEarlyReturn
            if (! \is_array($cursor) && ! \is_object($cursor)) {
                unset(
                    $cursor,
                    $localized,
                    $segments,
                    $segment
                );

                return null;
            }

            // Descend using array key access when the segment exists
            if (\is_array($cursor) && \array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } elseif (
                \is_object($cursor)
                && \property_exists($cursor, $segment)
            ) {
                // Read public property when present (rare for term payloads)
                $cursor = $cursor->{$segment};
            } else {
                unset(
                    $cursor,
                    $localized,
                    $segments,
                    $segment
                );

                return null;
            }
        }

        // Unwrap a leaf Statamic Value when present
        if ($cursor instanceof Value) {
            $cursor = $cursor->value();
        }

        unset(
            $localized,
            $segments,
            $segment
        );

        return $cursor;
    }
}
