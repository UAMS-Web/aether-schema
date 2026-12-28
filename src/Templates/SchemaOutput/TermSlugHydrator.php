<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\Compare;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Value;
use Statamic\Query\Builder;
use Statamic\Statamic;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;

/**
 * Hydrates raw term slugs, plain or qualified by taxonomy, into augmented term values,
 * memoized per request.
 */
class TermSlugHydrator
{
    /**
     * Request memo: {@see hydrateRawTermSlugValueToAugmentedValue()} results keyed by
     * input identity (objects) or content (scalar slug payloads).
     *
     * The hydration is a pure function of its input, but resolves term models via
     * Stache queries (~tens of ms per call); overlay bags repeat the same values for
     * every property parse of one schema object build, so without this memo a single
     * compose re-hydrates identical payloads hundreds of times.
     */
    private const string REQUEST_RAW_TERM_SLUG_HYDRATION_MEMO = '_app_schema_output_raw_term_slug_hydration_memo';

    /**
     * Memoized front for {@see hydrateRawTermSlugValueToAugmentedValue()}.
     *
     * Object inputs key on `spl_object_id` and keep a reference to the original
     * object inside the memo row so a recycled object id can never alias a different
     * instance; the row is only reused when the stored input is identical (`===`).
     * String and list-of-slug inputs key on content. Unkeyable shapes hydrate
     * directly (no memo).
     *
     * This site holds its reference in the memo row because the row already exists
     * to carry `in`/`out` for the content-keyed shapes. The two entity-keyed memos
     * have no such row, so they pin through {@see pinnedObjectIdentityKey()}
     * instead: same guarantee, different place to put it.
     *
     * @param  mixed  $present  Raw overlay value (Value, query builder, collection, slug string, or slug list)
     * @return mixed Hydrated loopable term collection, or the input when not hydratable
     */
    public function memoizedHydrateRawTermSlugValueToAugmentedValue(
        mixed $present
    ): mixed {
        // Build a memo key from object identity or scalar slug content
        $memoKey = null;

        // Key objects by identity (Value / query builder / collection instances are
        // shared across the property parses of one build via the memoized bags)
        if (\is_object($present)) {
            $memoKey = 'o'.spl_object_id($present);
        } elseif (\is_string($present) && $present !== '') { // Key bare slug strings by content
            $memoKey = 's'.$present;
        } elseif (\is_array($present) && $present !== [] && array_is_list($present)) {
            // Key lists by content when every item is a non-empty string slug
            $slugItems = [];

            // Walk each list item to confirm the all-string slug shape
            foreach ($present as $item) {
                if (! \is_string($item) || $item === '') {
                    $slugItems = null;

                    break;
                }

                $slugItems[] = $item;
            }

            // Use a content hash when the list is all string slugs
            if (\is_array($slugItems)) {
                $memoKey = 'l'.hash('xxh128', implode("\0", $slugItems));
            }

            unset($slugItems);
        }

        // Hydrate directly when no stable memo key shape applies
        if ($memoKey === null) {
            return $this->hydrateRawTermSlugValueToAugmentedValue($present);
        }

        $row = RequestAttributeMemo::remember(
            self::REQUEST_RAW_TERM_SLUG_HYDRATION_MEMO,
            $memoKey,
            fn (): array => [
                'in' => $present,
                'out' => $this->hydrateRawTermSlugValueToAugmentedValue($present),
            ]
        );

        // Reuse the memoized result only when the stored input is the same value: the
        // same object, or the same slug or slug list, which a content key implies
        if (
            \is_array($row)
            && \array_key_exists('in', $row)
            && \array_key_exists('out', $row)
            && $row['in'] === $present
        ) {
            return $row['out'];
        }

        // Fall back to a direct hydration when the memo row does not match
        return $this->hydrateRawTermSlugValueToAugmentedValue($present);
    }

    private function hydrateRawTermSlugValueToAugmentedValue(
        mixed $present
    ): mixed {
        if ($present instanceof Value) {
            $present = $present->value();
        }

        if (Compare::isQueryBuilder($present)) {
            /** @var Builder $present */
            return $present->get();
        }

        // A localized term implements the Term contract too
        if ($present instanceof Term) {
            return collect([$present]);
        }

        if ($present instanceof Collection) {
            $first = $present->first();
            if ($first instanceof Value) {
                $first = $first->value();
            }

            if ($first instanceof Term) {
                return $present;
            }

            $slugList = $present
                ->map(
                    function (mixed $item): ?string {
                        if ($item instanceof Value) {
                            $item = $item->value();
                        }

                        return \is_string($item) ? $item : null;
                    }
                )
                // Drops the empty strings as well as the nulls
                ->filter()
                ->values()
                ->all();

            /** @var list<string> $slugList */
            $hydrated = $this->termCollectionForPlainOrQualifiedTermSlugs(
                $slugList
            );

            return $hydrated instanceof Collection
                ? $hydrated
                : $present;
        }

        if (! \is_array($present) || $present === [] || ! array_is_list($present)) {
            if (\is_string($present) && $present !== '') {
                $hydrated = $this->termCollectionForPlainOrQualifiedTermSlugs(
                    [
                        $present,
                    ]
                );

                return $hydrated instanceof Collection
                    ? $hydrated
                    : $present;
            }

            return $present;
        }

        $first = $present[0];

        if ($first instanceof Value) {
            $first = $first->value();
        }

        if ($first instanceof Term) {
            return $this->termCollectionForAugmentedList($present);
        }

        $stringSlugs = [];

        foreach ($present as $item) {
            if ($item instanceof Value) {
                $item = $item->value();
            }

            if (! \is_string($item) || $item === '') {
                return $present;
            }

            $stringSlugs[] = $item;
        }

        $hydrated = $this->termCollectionForPlainOrQualifiedTermSlugs(
            $stringSlugs
        );

        return $hydrated instanceof Collection
            ? $hydrated
            : $present;
    }

    /**
     * @param  array<int, mixed>  $list
     * @return Collection<int, LocalizedTerm|Term>
     */
    private function termCollectionForAugmentedList(array $list): Collection
    {
        /** @var Collection<int, LocalizedTerm|Term> $out */
        $out = collect();

        foreach ($list as $item) {
            if ($item instanceof Value) {
                $item = $item->value();
            }

            // A localized term implements the Term contract too
            if ($item instanceof Term) {
                $out->push($item);
            }
        }

        return $out;
    }

    /**
     * Resolve a list of stored term references to concrete taxonomy term models.
     *
     * - Values containing `::` are treated as qualified Statamic term ids
     *   (`{taxonomy}::{slug}`) and passed to {@see TermFacade::find()}.
     * - Bare slugs (no `::`) are resolved with {@see TermFacade::query()} on `slug`
     *   across all taxonomies. If more than one term shares that slug, the first
     *   after sorting by `id` is used so the choice is stable (prefer qualified
     *   storage when slugs collide across taxonomies).
     * - The slug `0` is skipped. Every caller passes non-empty strings only.
     *
     * @param  list<string>  $slugs
     * @return Collection<int, LocalizedTerm|TaxonomyTerm>|null
     */
    private function termCollectionForPlainOrQualifiedTermSlugs(array $slugs): ?Collection
    {
        /** @var Collection<int, LocalizedTerm|TaxonomyTerm> $out */
        $out = collect();

        foreach ($slugs as $raw) {
            if ($raw === '0') {
                continue;
            }

            $term = $this->resolveTaxonomyTermForPlainOrQualifiedReference($raw);

            if ($term !== null) {
                $out->push($term);
            }
        }

        return $out->isNotEmpty() ? $out : null;
    }

    /**
     * Resolve one stored reference to a term model usable in schema Antlers loops.
     *
     * Preserves {@see LocalizedTerm} from {@see TermFacade::find()} so localized
     * fields remain readable inside `{{ taxonomy_field }} … {{ /taxonomy_field }}`
     * scopes.
     */
    private function resolveTaxonomyTermForPlainOrQualifiedReference(
        string $raw
    ): LocalizedTerm|TaxonomyTerm|null {
        // One compose resolves the same stored reference for every property and instance
        // that reads it, and each lookup is a Stache query
        $term = RenderScopedMemo::remember(
            'term_reference',
            $raw,
            fn (): LocalizedTerm|TaxonomyTerm|null => $this->lookUpTaxonomyTermForPlainOrQualifiedReference($raw)
        );

        return $term instanceof LocalizedTerm || $term instanceof TaxonomyTerm ? $term : null;
    }

    /**
     * Look one stored reference up in the Stache, without memoization.
     */
    private function lookUpTaxonomyTermForPlainOrQualifiedReference(
        string $raw
    ): LocalizedTerm|TaxonomyTerm|null {
        if (str_contains($raw, '::')) {
            $found = TermFacade::find($raw);

            return $this->unwrapStatamicTermFindToTaxonomyTerm($found);
        }

        /** @var Builder $termQuery */
        $termQuery = TermFacade::query()
            ->where(
                'slug',
                $raw
            );
        /** @var Collection<int, mixed> $matches */
        $matches = $termQuery->get();

        // With no match the first is null, and with one it is that match
        $sorted = $matches->sortBy(
            function (mixed $t): string {
                if (is_object($t) && method_exists($t, 'id')) {
                    $id = $t->id();

                    return \is_string($id) ? $id : '';
                }

                return '';
            }
        );

        return $this->unwrapStatamicTermFindToTaxonomyTerm(
            $sorted->first()
        );
    }

    private function unwrapStatamicTermFindToTaxonomyTerm(
        mixed $found
    ): LocalizedTerm|TaxonomyTerm|null {
        // Anything else, nothing found included, is no term
        if ($found instanceof LocalizedTerm) {
            return $found;
        }

        if ($found instanceof TaxonomyTerm) {
            return $found;
        }

        return null;
    }
}
