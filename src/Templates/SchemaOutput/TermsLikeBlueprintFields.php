<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Statamic\Contracts\Data\Augmentable;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Value;
use Statamic\Fieldtypes\Grid as GridFieldtype;
use Statamic\Fieldtypes\Group as GroupFieldtype;
use Statamic\Fieldtypes\Replicator as ReplicatorFieldtype;
use Statamic\Fieldtypes\Terms as TermsFieldtype;
use Statamic\Support\Arr;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;

/**
 * Finds the terms-like fields on a blueprint, grouped by handle, and picks the field that
 * holds a stored term.
 */
class TermsLikeBlueprintFields
{
    /**
     * Request attribute: memoized
     * {@see collectTermsLikeBlueprintFieldsGroupedByHandle()} results keyed by
     * {@see antlersEntityContextCacheKey()} (blueprint walk repeats for every Antlers
     * replicator row on the same subject entry).
     */
    private const string REQUEST_TERMS_LIKE_BLUEPRINT_FIELDS_GROUPED_CACHE = '_app_schema_output_terms_like_blueprint_grouped';

    private const string REQUEST_TERMS_LIKE_LOOKUP_MEMO = '_app_schema_output_terms_like_lookup';

    public function __construct(
        private readonly ObjectIdentityKeys $identityKeys,
    ) {}

    /**
     * Collect nested terms-like blueprint fields grouped by handle.
     *
     * Duplicate handles (for example identical `organization` fields in distinct
     * replicator sets) keep every candidate Field so callers can resolve `max_items`
     * ambiguity before augmenting overlay values for schema Antlers.
     *
     * @return array<string, list<Field>>
     */
    public function collectTermsLikeBlueprintFieldsGroupedByHandle(
        EntryContract|Term|null $contextEntity
    ): array {
        if (! $contextEntity instanceof Augmentable) {
            return [];
        }

        $memoKey = $this->identityKeys->antlersEntityContextCacheKey($contextEntity);

        /** @var array<string, list<Field>> $grouped */
        $grouped = RequestAttributeMemo::remember(
            self::REQUEST_TERMS_LIKE_BLUEPRINT_FIELDS_GROUPED_CACHE,
            $memoKey,
            fn (): array => $this->collectTermsLikeBlueprintFieldsGroupedByHandleUncached(
                $contextEntity
            )
        );

        return $grouped;
    }

    /**
     * @return array<string, list<Field>>
     */
    private function collectTermsLikeBlueprintFieldsGroupedByHandleUncached(
        Augmentable $contextEntity
    ): array {
        // Check whether the augmentable declares a blueprint for field discovery.
        if (! method_exists($contextEntity, 'blueprint')) {
            return [];
        }

        $blueprint = $contextEntity->blueprint();

        if ($blueprint === null) {
            return [];
        }

        /** @var Blueprint $blueprint */
        $blueprintFields = $blueprint->fields()->all();

        /** @var array<string, list<Field>> $groupedByHandle */
        $groupedByHandle = [];

        foreach ($blueprintFields as $field) {
            /** @var Field $field */
            $this->collectTermsLikeFieldHandlesFromField(
                $field,
                $groupedByHandle
            );

            unset($field);
        }

        unset($blueprint);

        return $groupedByHandle;
    }

    /**
     * @param  array<string, list<Field>>  $groupedByHandle
     */
    private function collectTermsLikeFieldHandlesFromField(
        Field $field,
        array &$groupedByHandle
    ): void {
        $ft = $field->fieldtype();

        if ($ft instanceof TermsFieldtype) {
            $rawHandle = $field->handle();
            $termsHandle = \is_scalar($rawHandle) ? (string) $rawHandle : '';
            $groupedByHandle[$termsHandle] ??= [];
            $groupedByHandle[$termsHandle][] = $field;

            unset($ft, $rawHandle, $termsHandle);

            return;
        }

        if ($ft instanceof ReplicatorFieldtype) {
            /** @var iterable<array-key, array<string, mixed>> $flattenedSetsConfig */
            $flattenedSetsConfig = $ft->flattenedSetsConfig();
            foreach ($flattenedSetsConfig as $setConfig) {
                $nested = new Fields(
                    Arr::get(
                        $setConfig,
                        'fields',
                        []
                    ),
                    $field->parent(),
                    $field,
                    -1
                );
                foreach ($nested->all() as $child) {
                    /** @var Field $child */
                    $this->collectTermsLikeFieldHandlesFromField(
                        $child,
                        $groupedByHandle
                    );
                }
            }

            unset($ft);

            return;
        }

        if ($ft instanceof GridFieldtype) {
            /** @var Fields $gridFields */
            $gridFields = $ft->fields(-1);
            foreach ($gridFields->all() as $child) {
                /** @var Field $child */
                $this->collectTermsLikeFieldHandlesFromField(
                    $child,
                    $groupedByHandle
                );
            }

            unset($child, $ft);

            return;
        }

        if ($ft instanceof GroupFieldtype) {
            /** @var Fields $groupFields */
            $groupFields = $ft->fields();
            foreach ($groupFields->all() as $child) {
                /** @var Field $child */
                $this->collectTermsLikeFieldHandlesFromField(
                    $child,
                    $groupedByHandle
                );
            }

            unset($child, $ft);

            return;
        }

        unset($ft);
    }

    /**
     * Resolve duplicate blueprint term fields (same handle, different replicator
     * sets) using {@see Field::get('max_items')} plus the merged storage shape.
     *
     * A single candidate is returned by every branch. Where a list or collection
     * finds no multi-select candidate, every candidate caps at one item, so the
     * first candidate is also the first single-item one.
     *
     * @param  list<Field>  $candidates
     */
    public function selectTermsLikeBlueprintFieldForMergedValue(
        array $candidates,
        mixed $present
    ): ?Field {
        $normalizedCandidates = [];

        foreach ($candidates as $candidate) {
            $normalizedCandidates[] = $candidate;

            unset($candidate);
        }

        unset($candidates);

        if ($normalizedCandidates === []) {
            return null;
        }

        // Keep the candidates whose taxonomies hold the stored term, so a handle shared
        // by two sets augments through the set that owns the term
        $normalizedCandidates = $this->termsLikeCandidatesHoldingStoredTerm(
            $normalizedCandidates,
            $present
        );

        $inspected = $present instanceof Value
            ? $present->value()
            : $present;

        $maxItemsOneFields = [];
        $multiSelectFields = [];

        foreach ($normalizedCandidates as $candidateField) {
            if ($this->blueprintTermsFieldUsesMaxItemsOne($candidateField)) {
                $maxItemsOneFields[] = $candidateField;

                unset($candidateField);

                continue;
            }

            $multiSelectFields[] = $candidateField;

            unset($candidateField);
        }

        if (
            \is_string($inspected)
            && trim($inspected) !== ''
        ) {
            return $maxItemsOneFields[0] ?? $normalizedCandidates[0];
        }

        if (
            \is_array($inspected)
            && $inspected !== []
            && array_is_list($inspected)
        ) {
            return $multiSelectFields[0] ?? $normalizedCandidates[0];
        }

        if ($inspected instanceof Term) {
            return $maxItemsOneFields[0] ?? $normalizedCandidates[0];
        }

        if (
            $inspected instanceof Collection
            && $inspected->isNotEmpty()
        ) {
            return $multiSelectFields[0] ?? $normalizedCandidates[0];
        }

        return $normalizedCandidates[0];
    }

    /**
     * Narrow same-handle terms fields to those whose taxonomies hold the stored term.
     *
     * Two replicator sets can each declare a terms field under one handle with a
     * different taxonomy (`activity` on a degree row and on a certification row).
     * Augmenting a stored slug through the wrong set's field finds no term, since
     * `statamic/cms` 6.43.0 keys its single-term augmentation cache by the
     * taxonomy-qualified id (statamic/cms#15974). Only a bare or qualified slug is
     * looked up; a value that is already a term, or that no candidate holds, keeps
     * every candidate.
     *
     * @param  list<Field>  $candidates
     * @return list<Field>
     */
    private function termsLikeCandidatesHoldingStoredTerm(
        array $candidates,
        mixed $present
    ): array {
        // A single candidate is the only choice there is
        if (\count($candidates) < 2) {
            return $candidates;
        }

        // Read the first stored slug or id, unwrapping a field value to its raw value
        $raw = $present instanceof Value
            ? $present->raw()
            : $present;

        if (\is_array($raw) && array_is_list($raw)) {
            $raw = $raw[0] ?? null;
        }

        if (! \is_string($raw) || trim($raw) === '') {
            return $candidates;
        }

        $token = trim($raw);
        $separator = strpos($token, '::');
        $qualifiedTaxonomy = $separator === false
            ? null
            : substr($token, 0, $separator);
        $slug = $separator === false
            ? $token
            : substr($token, $separator + 2);

        $holding = [];

        foreach ($candidates as $candidate) {
            foreach ((array) $candidate->get('taxonomies') as $taxonomy) {
                // Skip a taxonomy a qualified id does not name
                if (
                    ! \is_string($taxonomy)
                    || ($qualifiedTaxonomy !== null && $qualifiedTaxonomy !== $taxonomy)
                ) {
                    continue;
                }

                $termId = $taxonomy.'::'.$slug;

                // Many property templates inspect the same stored slug against the same taxonomies.
                if (RequestAttributeMemo::remember(
                    self::REQUEST_TERMS_LIKE_LOOKUP_MEMO,
                    $termId,
                    static fn (): bool => TermFacade::find($termId) !== null
                )) {
                    $holding[] = $candidate;

                    break;
                }
            }
        }

        return $holding === [] ? $candidates : $holding;
    }

    private function blueprintTermsFieldUsesMaxItemsOne(
        Field $field
    ): bool {
        $maxItems = $field->get('max_items');

        return $maxItems === 1
            || $maxItems === '1';
    }
}
