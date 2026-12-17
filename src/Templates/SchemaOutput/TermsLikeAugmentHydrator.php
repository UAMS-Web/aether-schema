<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Compare;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Fieldtypes\Terms as TermsFieldtype;
use Statamic\Query\Builder;
use Statamic\Statamic;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Hydrates the terms-like fields of a merged Antlers context, through the terms blueprint
 * field augment where one applies, memoized per request.
 */
class TermsLikeAugmentHydrator
{
    /**
     * Request bag: memoized
     * {@see hydrateMergedContextTermsLikeValueViaTermsBlueprintFieldAugment()}
     * outputs keyed by parent + field + raw payload signature.
     */
    private const string REQUEST_TERMS_LIKE_AUGMENT_MEMO = '_app_schema_output_terms_like_augment_memo';

    public function __construct(
        private readonly JsonLdCompositionProfiler $jsonLdCompositionProfiler,
        private readonly JsonLdBuildProgress $progress,
        private readonly ObjectIdentityKeys $identityKeys,
        private readonly AntlersTemplateReferences $templateReferences,
        private readonly TermsLikeBlueprintFields $termsFields,
        private readonly TermSlugHydrator $termSlugs,
    ) {}

    /**
     * For every Statamic "terms" fieldtype (including {@see TermsFieldtype} subclasses
     * such as `terms_search_index`) in the context entity's blueprint, plus nested
     * replicator / grid / group children, if that field handle is present in the
     * merged Antlers context, ensure raw slug storage is turned into a loopable model
     * collection.
     *
     * Top-level only: {@see hydrateTermsLikeFieldValuesForSchemaAntlersContext}.
     * Plain slugs: {@see termCollectionForPlainOrQualifiedTermSlugs}.
     *
     * @param  array<string, list<Field>>  $groupedTermsLikeBlueprintFieldsByHandle
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function hydrateMergedContextTermsLikeFieldsIfRawSlugs(
        EntryContract|Term|null $contextEntity,
        array $context,
        array $groupedTermsLikeBlueprintFieldsByHandle
    ): array {
        foreach ($groupedTermsLikeBlueprintFieldsByHandle as $handle => $candidates) {
            if ($handle === '') {
                unset($handle);

                continue;
            }

            if (! \array_key_exists($handle, $context)) {
                unset($handle);

                continue;
            }

            $selectedBlueprintField = $this->termsFields->selectTermsLikeBlueprintFieldForMergedValue(
                $candidates,
                $context[$handle]
            );

            $context[$handle] = $this->hydrateMergedContextTermsLikeFieldHandleValue(
                $selectedBlueprintField,
                $contextEntity,
                $context[$handle]
            );

            unset($handle);
        }

        return $context;
    }

    /**
     * Turn raw term slug values on Antlers overlay keys into loopable term
     * collections when they were not handled by
     * `hydrateMergedContextTermsLikeFieldsIfRawSlugs` (for example the template
     * references only `schema_primary_related_taxonomy_term`, so the grouped
     * blueprint map does not include `activity`).
     *
     * When the snippet does not reference
     * `schema_primary_related_taxonomy_term`, only keys that
     * `antlersTemplateReferencedIdentifierSet()` finds in `$template` are
     * considered so large overlay bags stay cheap.
     *
     * @param  array<string, mixed>  $context  Merged base + overlay context
     * @param  array<string, mixed>  $antlersContext  Caller overlay keys and values
     * @param  string  $template  Antlers source for this nested row
     * @return array<string, mixed>
     */
    public function hydrateAntlersOverlayTermSlugValuesIfRaw(
        array $context,
        array $antlersContext,
        string $template
    ): array {
        // Check whether primary-term injection can run for this snippet
        $templateReferencesPrimaryRelatedTaxonomyTerm = str_contains(
            $template,
            SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM
        );

        /** @var array<string, true>|null $referencedIdentifiers */
        $referencedIdentifiers = null;

        foreach (array_keys($antlersContext) as $overlayKey) {
            if ($overlayKey === '') {
                unset($overlayKey);

                continue;
            }

            // An overlay key is never a numeric string equal to a reserved key, so a loose comparison equals the strict one
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($overlayKey, SchemaOutputService::RESERVED_ANTLERS_OVERLAY_KEYS, true)) {
                unset($overlayKey);

                continue;
            }

            if (! \array_key_exists($overlayKey, $context)) {
                unset($overlayKey);

                continue;
            }

            // Skip overlay keys this template cannot read (avoids term queries for
            // unrelated snapshot fields unless primary-term wiring needs them).
            if (! $templateReferencesPrimaryRelatedTaxonomyTerm) {
                // The identifier set is a pure function of the template, so computing it again gives the same set
                // @pest-mutate-ignore: CoalesceEqualToEqual
                $referencedIdentifiers ??= $this->templateReferences->antlersTemplateReferencedIdentifierSet(
                    $template
                );

                if (! isset($referencedIdentifiers[$overlayKey])) {
                    unset($overlayKey);

                    continue;
                }
            }

            $overlayPresent = $antlersContext[$overlayKey];

            if (! $this->mergedContextTermsLikeValueNeedsBlueprintAwareAugment($overlayPresent)) {
                unset(
                    $overlayKey,
                    $overlayPresent
                );

                continue;
            }

            $context[$overlayKey] = $this->termSlugs->memoizedHydrateRawTermSlugValueToAugmentedValue(
                $overlayPresent
            );

            unset(
                $overlayKey,
                $overlayPresent
            );
        }

        unset(
            $referencedIdentifiers,
            $templateReferencesPrimaryRelatedTaxonomyTerm
        );

        return $context;
    }

    private function mergedContextTermsLikeValueNeedsBlueprintAwareAugment(
        mixed $present
    ): bool {
        if ($present instanceof Value) {
            return $this->mergedContextTermsLikeValueNeedsBlueprintAwareAugment(
                $present->raw()
            );
        }

        if ($present instanceof Collection) {
            if ($present->isEmpty()) {
                unset($present);

                return false;
            }

            foreach ($present as $item) {
                if (
                    ! $item instanceof TaxonomyTerm
                    && ! $item instanceof LocalizedTerm
                ) {
                    unset(
                        $item,
                        $present
                    );

                    return true;
                }

                unset($item);
            }

            unset($present);

            return false;
        }

        if (
            \is_string($present)
            && trim($present) !== ''
        ) {
            unset($present);

            return true;
        }

        if (
            \is_array($present)
            && $present !== []
            && array_is_list($present)
        ) {
            foreach ($present as $slugCandidate) {
                if (! \is_string($slugCandidate) || $slugCandidate === '') {
                    unset(
                        $present,
                        $slugCandidate
                    );

                    return false;
                }

                unset($slugCandidate);
            }

            unset($present);

            return true;
        }

        unset($present);

        return false;
    }

    private function hydrateMergedContextTermsLikeFieldHandleValue(
        ?Field $blueprintField,
        EntryContract|Term|null $contextEntity,
        mixed $present
    ): mixed {
        if (
            $blueprintField instanceof Field
            && (
                $contextEntity instanceof EntryModel
                || $contextEntity instanceof LocalizedTerm
            )
            && $this->mergedContextTermsLikeValueNeedsBlueprintAwareAugment($present)
        ) {
            $resolvedAugment = $this->hydrateMergedContextTermsLikeValueViaTermsBlueprintFieldAugment(
                $blueprintField,
                $contextEntity,
                $present
            );

            return $this->normalizeTermsLikeAugmentedResolutionToAntlersLoopableCollection(
                $resolvedAugment
            );
        }

        return $this->termSlugs->memoizedHydrateRawTermSlugValueToAugmentedValue($present);
    }

    private function hydrateMergedContextTermsLikeValueViaTermsBlueprintFieldAugment(
        Field $blueprintField,
        EntryModel|LocalizedTerm $parentAugmentable,
        mixed $present
    ): mixed {
        $memoKey = $this->termsLikeAugmentMemoItemKey(
            $blueprintField,
            $parentAugmentable,
            $present
        );

        return RequestAttributeMemo::remember(
            self::REQUEST_TERMS_LIKE_AUGMENT_MEMO,
            $memoKey,
            function () use (
                $blueprintField,
                $parentAugmentable,
                $present
            ): mixed {
                $uncachedStart = microtime(true);
                $built = $this->hydrateMergedContextTermsLikeValueViaTermsBlueprintFieldAugmentUncached(
                    $blueprintField,
                    $parentAugmentable,
                    $present
                );
                $uncachedMs = $this->progress->elapsedMsSince($uncachedStart);

                $this->jsonLdCompositionProfiler->recordAugmentUncachedSample(
                    $uncachedMs
                );

                return $built;
            }
        );
    }

    /**
     * Uncached blueprint-field augment (see memo wrapper).
     */
    private function hydrateMergedContextTermsLikeValueViaTermsBlueprintFieldAugmentUncached(
        Field $blueprintField,
        EntryModel|LocalizedTerm $parentAugmentable,
        mixed $present
    ): mixed {
        $rawForField = $present instanceof Value
            ? $present->raw()
            : $present;

        // The Value built below sets its augmentable as the parent of the fieldtype's
        // field, so the working field needs no parent set here.
        $workingField = new Field($blueprintField->handle(), $blueprintField->config());
        $workingField->setParentField(
            $blueprintField->parentField(),
            $blueprintField->parentIndex()
        );
        $workingField->setValue($rawForField);

        // `Field::augment()` returns a copy of the field whose value is exactly this
        // Value: the field's raw value, handle, fieldtype and parent. Building it here
        // reads the augmented result directly, where `Field::value()` is untyped and
        // needed a check that could never fail.
        $augmented = new Value(
            $rawForField,
            $workingField->handle(),
            $workingField->fieldtype(),
            $parentAugmentable
        );

        return $augmented->value();
    }

    /**
     * Stable memo key for request-scoped terms augment cache.
     */
    private function termsLikeAugmentMemoItemKey(
        Field $blueprintField,
        EntryModel|LocalizedTerm $parentAugmentable,
        mixed $present
    ): string {
        $parentKey = $this->memoKeyForTermsAugmentParent($parentAugmentable);
        $rawFieldHandle = $blueprintField->handle();
        $fieldHandle = \is_scalar($rawFieldHandle) ? $rawFieldHandle : '';
        $fieldSig = $fieldHandle."\0".hash(
            'xxh128',
            serialize($blueprintField->config())
        );
        $rawForPayload = $present instanceof Value
            ? $present->raw()
            : $present;
        $payloadSig = $this->stableSignatureForTermsAugmentPresentPayload($rawForPayload);

        return hash(
            'xxh128',
            $parentKey."\0".$fieldSig."\0".$payloadSig
        );
    }

    private function memoKeyForTermsAugmentParent(
        EntryModel|LocalizedTerm $parentAugmentable
    ): string {
        try {
            $id = $parentAugmentable->id();

            if (\is_string($id) && $id !== '') {
                return $parentAugmentable::class.'::'.$id;
            }
        } catch (\Throwable) {
            // Partial test doubles may omit id(); fall back to object identity.
        }

        // Same hazard and same mitigation as antlersEntityContextCacheKey() above:
        // pin the object so its id cannot be reissued to a later entity while this
        // memo can still be read. Namespaced by class, matching the id
        // branch, so an entry and a term cannot collide on one pinned identity.
        return $parentAugmentable::class.'::'.$this->identityKeys->pinnedObjectIdentityKey($parentAugmentable);
    }

    private function stableSignatureForTermsAugmentPresentPayload(mixed $raw): string
    {
        if ($raw === null) {
            return 'null';
        }

        if (\is_string($raw)) {
            return 's:'.$raw;
        }

        if (
            \is_array($raw)
            && $raw !== []
            && array_is_list($raw)
        ) {
            $strings = [];

            foreach ($raw as $slugCandidate) {
                if (\is_string($slugCandidate) && $slugCandidate !== '') {
                    $strings[] = $slugCandidate;
                }
            }

            sort($strings);

            return 'l:'.implode("\0", $strings);
        }

        return 'x:'.hash(
            'xxh128',
            serialize($raw)
        );
    }

    private function normalizeTermsLikeAugmentedResolutionToAntlersLoopableCollection(
        mixed $resolvedAugment
    ): mixed {
        if (Compare::isQueryBuilder($resolvedAugment)) {
            /** @var Builder $resolvedAugment */
            return $resolvedAugment->get();
        }

        if ($resolvedAugment === null) {
            return collect();
        }

        // Keep {@see LocalizedTerm} instances, which implement the Term contract, as
        // they are so localized blueprint keys (for example `schema_object` on
        // taxonomy terms) resolve inside Antlers loops; peeled {@see TaxonomyTerm}
        // models omit localized-only storage for `Term::get()`.
        if ($resolvedAugment instanceof Term) {
            return collect([$resolvedAugment]);
        }

        return $resolvedAugment;
    }
}
