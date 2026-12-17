<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Collection;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Term;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

/**
 * Resolves keyword strings from subject matter entries, or terms shaped like them, reached
 * through the relationship traversal modes.
 */
final class SubjectMatterKeywordResolver
{
    public function __construct(
        private readonly RelationshipTargetNormalizer $targetNormalizer,
        private readonly DirectModeTargetCollector $directCollector,
        private readonly SecondaryModeTargetCollector $secondaryCollector,
        private readonly TertiaryModeTargetCollector $tertiaryCollector,
        private readonly ContextEntityResolver $contextEntities,
    ) {}

    /**
     * Resolve keyword strings from subject_matter entries (or equivalently
     * shaped terms) reached via the same direct/secondary parameters as
     * {@see SchemaThingFromRelationshipResolver::resolve()}.
     *
     * Each entry or term contributes its `title`, each `alternate_name` row `text`, and
     * each `same_as` row `url`. Order is preserved; duplicates within the
     * combined traversal are omitted.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters (`direct`, `secondary`, or `tertiary`, matching
     *                                        {@see SchemaThingFromRelationshipResolver::resolve()}).
     * @return string JSON array of strings.
     */
    public function resolveSubjectMatterKeywords(
        array $context,
        array $params
    ): string {
        // Read traversal mode from parameters
        $modeRaw = $params['mode'] ?? 'direct';

        // Normalize mode to direct, secondary, or tertiary
        $mode = \is_string($modeRaw) ? strtolower(trim($modeRaw)) : 'direct';

        // Default unsupported modes to direct
        if (
            $mode !== 'secondary'
            && $mode !== 'tertiary'
        ) {
            $mode = 'direct';
        }

        // ---
        // Context entity is only required for direct-mode collection (same as
        // schema_thing_from_relationship); secondary/tertiary collection does not use it.
        // ---
        $contextEntity = null;

        // Collect target entities using the same paths as schema_thing_from_relationship
        if ($mode === 'tertiary') {
            // Collect via tertiary traversal (e.g. segment assets -> series -> about)
            $targets = $this->tertiaryCollector->collectTargetsForTertiaryMode(
                $context,
                $params
            );
        } elseif ($mode === 'secondary') {
            // Collect via one secondary hop from context
            $targets = $this->secondaryCollector->collectTargetsForSecondaryMode(
                $context,
                $params
            );
        } else {
            // Collect from direct relationship fields on context
            $contextEntity = $this->contextEntities->resolveContextEntity($context);
            $targets = $this->directCollector->collectTargetsForDirectMode(
                $context,
                $params,
                $contextEntity
            );
        }

        // Check whether any targets remain after collection
        if ($targets === []) {
            unset(
                $contextEntity,
                $mode,
                $modeRaw,
                $targets
            );

            // With no targets the loop below adds nothing and the same empty list is encoded.
            // @pest-mutate-ignore: RemoveEarlyReturn
            return '[]';
        }

        // Initialize ordered keyword list and a deduplication map
        $strings = [];

        $seenKeys = [];

        // Walk each resolved target and expand taxonomy term fields into keywords
        foreach ($targets as $target) {
            // Normalize structured target payloads to a plain entity
            $normalized = $this->targetNormalizer->normalizeResolvedTarget($target);

            // Read the entity from the normalized payload
            $entity = $normalized['entity'];

            // Resolve a concrete taxonomy term when the target is term-like
            $term = $this->unwrapTaxonomyTermFromTargetEntity($entity);

            // Read keywords from a term, or from an entry: subject matter is a collection,
            // so its targets are entries
            if ($term instanceof TaxonomyTerm) {
                $keywords = $this->keywordStringsFromTaxonomyTermDefaultLocale($term);
            } elseif ($entity instanceof EntryModel) {
                /** @var Collection<array-key, mixed> $entryData */
                $entryData = $entity->data();
                $keywords = $this->keywordStringsFromData($entryData->all());
            } else {
                // Skip targets that are neither taxonomy terms nor entries
                unset(
                    $entity,
                    $normalized,
                    $target,
                    $term
                );

                continue;
            }

            // Append each keyword string from the target's stored data (each one
            // is non-empty: keywordStringsFromData() keeps only non-empty strings)
            foreach ($keywords as $keyword) {
                // Record first-seen keywords only
                if (! isset($seenKeys[$keyword])) {
                    // The map is read only with isset(), which is true for a stored false too.
                    // @pest-mutate-ignore: TrueToFalse
                    $seenKeys[$keyword] = true;
                    $strings[] = $keyword;
                }
            }

            unset(
                $entity,
                $entryData,
                $keywords,
                $normalized,
                $target,
                $term
            );
        }

        // Encode keyword strings as JSON
        $json = json_encode(
            $strings,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        // Unset local variables to free memory
        unset(
            $contextEntity,
            $mode,
            $modeRaw,
            $seenKeys,
            $strings,
            $targets
        );

        // Return JSON or a safe empty array when encoding fails
        return $json !== false ? $json : '[]';
    }

    /**
     * Normalize a relationship target entity to a concrete taxonomy term.
     *
     * @param  mixed  $entity  Resolved target entity.
     * @return TaxonomyTerm|null Concrete term, or null when not term-like.
     */
    private function unwrapTaxonomyTermFromTargetEntity(
        mixed $entity
    ): ?TaxonomyTerm {
        // Accept concrete taxonomy terms immediately
        if ($entity instanceof TaxonomyTerm) {
            return $entity;
        }

        // Unwrap localized term facades to their shared term model
        if ($entity instanceof LocalizedTerm) {
            // Read the underlying taxonomy term from the localized wrapper
            $term = $entity->term();

            // Return the term when it is a concrete TaxonomyTerm instance
            // LocalizedTerm::term() always holds a concrete Term, so the check never fails.
            // @pest-mutate-ignore: InstanceOfToTrue
            return $term instanceof TaxonomyTerm ? $term : null;
        }

        // Return null when the entity cannot be treated as a taxonomy term
        return null;
    }

    /**
     * Collect keyword strings from a term's default locale stored data.
     *
     * @param  TaxonomyTerm  $term  Subject matter (or compatible) term.
     * @return array<int, string> Non-empty strings in stable order.
     */
    private function keywordStringsFromTaxonomyTermDefaultLocale(
        TaxonomyTerm $term
    ): array {
        // Resolve default locale representation for consistent field reads
        /** @var LocalizedTerm|null $localized */
        $localized = $term->inDefaultLocale();

        // Return no strings when the default locale is unavailable
        if ($localized === null) {
            unset($localized);

            return [];
        }

        // Read raw term field values from default locale data
        /** @var Collection<array-key, mixed> $localizedData */
        $localizedData = $localized->data();

        // Unset local variables to free memory
        unset($localized);

        return $this->keywordStringsFromData($localizedData->all());
    }

    /**
     * Collect keyword strings from stored subject data: the title, each
     * `alternate_name` row's `text`, and each `same_as` row's `url`.
     *
     * @param  array<array-key, mixed>  $data  Stored field values of a term or entry.
     * @return list<string> Keyword strings in field order.
     */
    private function keywordStringsFromData(
        array $data
    ): array {
        // Start with the primary title when present
        $out = [];

        // Read title as the first keyword when it is a non-empty string
        $title = $data['title'] ?? null;

        // Check if the title is a non-empty string
        if (\is_string($title) && $title !== '') {
            // Append the title keyword
            $out[] = $title;
        }

        // Merge alternate name texts from replicator rows
        $out = array_merge(
            $out,
            $this->extractNonEmptyStringsFromReplicatorRows(
                $data['alternate_name'] ?? null,
                'text'
            )
        );

        // Merge sameAs URLs from replicator rows
        $out = array_merge(
            $out,
            $this->extractNonEmptyStringsFromReplicatorRows(
                $data['same_as'] ?? null,
                'url'
            )
        );

        // Unset local variables to free memory
        unset(
            $data,
            $title
        );

        return $out;
    }

    /**
     * Read a string row key from each replicator row when present.
     *
     * @param  mixed  $raw  Replicator field value.
     * @param  string  $rowKey  Row key to read (`text`, `url`, ...).
     * @return array<int, string> Non-empty string values in row order.
     */
    private function extractNonEmptyStringsFromReplicatorRows(
        mixed $raw,
        string $rowKey
    ): array {
        // Return no values when the raw payload is not a list of rows
        if (! \is_array($raw)) {
            unset($raw);

            return [];
        }

        // Initialize collected strings
        $found = [];

        // Walk each replicator row
        foreach ($raw as $row) {
            // Skip rows that are not associative arrays
            if (! \is_array($row)) {
                unset($row);

                continue;
            }

            // Read the configured row key from the row
            $value = $row[$rowKey] ?? null;

            // Append non-empty string values
            if (\is_string($value) && $value !== '') {
                $found[] = $value;
            }

            unset(
                $row,
                $value
            );
        }

        unset($raw);

        return $found;
    }
}
