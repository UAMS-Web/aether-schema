<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Statamic\Assets\Asset as StatamicAsset;
use Statamic\Contracts\Data\Augmentable;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Compare;
use Statamic\Facades\URL;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Value;
use Statamic\Fieldtypes\Link\ArrayableLink;
use Statamic\Query\Builder;
use Statamic\Statamic;
use Statamic\Structures\Page;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\Schema\Support\AudioSeries;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Builds the Antlers context a schema template is parsed with: the entity values, the
 * augmented field values, the hydrated terms and the canonical URL keys.
 */
class AntlersContextBuilder
{
    /**
     * Request attribute: memoized `buildAntlersContextFromEntity` bags keyed by
     * entity id.
     */
    private const string REQUEST_ANTLERS_ENTITY_CONTEXT_CACHE = '_app_schema_output_antlers_entity_context';

    /**
     * Fieldtypes whose augmented values must not be merged into schema Antlers
     * context (they recurse into schema rendering or are otherwise unsafe here).
     *
     * @var list<string>
     */
    private const array SCHEMA_ANTLERS_CONTEXT_SKIP_AUGMENTATION_FIELD_TYPES = [
        'schema_object',
    ];

    public function __construct(
        private readonly ObjectIdentityKeys $identityKeys,
    ) {}

    /**
     * Build the Antlers variable bag for an entry or term.
     *
     * Build context from merged `values()` / `data()` (includes computed fields)
     * plus targeted augmentation for Link and similar fieldtypes. Full
     * `toEvaluatedAugmentedArray()` is avoided so heavy fieldtypes (for example
     * `schema_object`) are not evaluated while assembling schema Antlers scope.
     *
     * @param  EntryContract|Term|null  $contextEntity  Source entry or term
     * @return array<string, mixed> Variables for Antlers parsing
     */
    public function buildAntlersContextFromEntity(
        EntryContract|Term|null $contextEntity
    ): array {
        // Return an empty bag when there is no entity
        if ($contextEntity === null) {
            return [];
        }

        // ---
        // Reuse or materialize the flattened values/terms/url bag once per entity per
        // request
        // ---
        $memoKey = $this->identityKeys->antlersEntityContextCacheKey($contextEntity);

        $resolved = RequestAttributeMemo::remember(
            self::REQUEST_ANTLERS_ENTITY_CONTEXT_CACHE,
            $memoKey,
            fn (): array => $this->materializeAntlersContextFromEntity($contextEntity)
        );

        if (! \is_array($resolved)) {
            // Unset local variables to free up memory
            unset(
                $memoKey,
                $resolved
            );

            return [];
        }

        // Unset local variables to free up memory
        unset(
            $memoKey
        );

        /** @var array<string, mixed> $resolved */
        return $resolved;
    }

    /**
     * Build the Antlers variable bag for an entry or term without request memoization.
     *
     * Merges `values()` / `data()`, hydrates terms-like fields, then overlays
     * Statamic augmented values for every blueprint field except blocked types
     * (e.g., `schema_object`) so nested computed subfields match normal Antlers.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @return array<string, mixed> Variables for Antlers parsing
     */
    private function materializeAntlersContextFromEntity(
        EntryContract|Term $contextEntity
    ): array {
        // Read merged raw values (includes computed collection fields)
        $context = $this->extractRawMergedValuesBagFromEntity($contextEntity);

        // Return an empty array when no variable bag is available
        if ($context === null) {
            return [];
        }

        // Overlay augmented field values (fieldtype-agnostic; skip recursion-prone types)
        if ($contextEntity instanceof Augmentable) {
            $context = $this->overlayAugmentedFieldTypeValuesForSchemaAntlersContext(
                $contextEntity,
                $context
            );
        }

        // ---
        // Replace raw terms field storage (or query builders from augmentation) with Term
        // collections
        // ---
        $context = $this->hydrateTermsLikeFieldsIfSupportedForSchemaAntlersContext(
            $contextEntity,
            $context
        );

        // Merge canonical URL keys for schema Antlers (e.g. `{{ permalink }}`)
        $context = $this->applyScopedEntryAliasToSchemaAntlersContext(
            $this->mergeCanonicalUrlKeysIntoSchemaAntlersContext(
                $contextEntity,
                $context
            ),
            $contextEntity
        );

        // Expose the podcast-episode gate for audio entries
        return $this->injectAudioSeriesPodcastSignal(
            $context,
            $contextEntity
        );
    }

    /**
     * Set the `is_podcast_episode` Antlers gate from an audio entry's `series`.
     *
     * A podcast episode is an audio entry whose selected `series` (`audio_series`)
     * term declares the `podcast` subtype. Computing it here, once per
     * entity, memoized by {@see buildAntlersContextFromEntity}, lets the shared
     * audio schema templates gate podcast-only properties on
     * `{{ if is_podcast_episode }}` without depending on terms-field augmentation
     * (which does not hydrate under synthetic in-memory fixtures). A term context
     * carries no `series` field, so the gate is only injected for entries.
     *
     * @param  array<string, mixed>  $context  The built Antlers variable bag
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @return array<string, mixed> Context with the gate set for entry contexts
     */
    private function injectAudioSeriesPodcastSignal(
        array $context,
        EntryContract|Term $contextEntity
    ): array {
        // Only an entry context can be an audio series; a term never gates, and
        // {@see AudioSeries::entrySeriesHasSubtype} itself returns false unless the
        // entry's `series` field targets `audio_series` (the field is shared with
        // the video collections), so this is a cheap no-op for non-audio entries.
        if ($contextEntity instanceof EntryModel) {
            $context[SchemaOutputService::ANTLERS_IS_PODCAST_EPISODE] = AudioSeries::entrySeriesHasSubtype(
                $contextEntity,
                AudioSeries::SUBTYPE_PODCAST
            );
        }

        return $context;
    }

    /**
     * Read merged field values from the entity without evaluating every fieldtype.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @return array<string, mixed>|null Flattened values, or null when unavailable
     */
    private function extractRawMergedValuesBagFromEntity(
        EntryContract|Term $contextEntity
    ): ?array {
        // Prefer Statamic merged values() when present (origin + computed data)
        if (method_exists($contextEntity, 'values')) {
            // Read the merged values collection or bag
            $values = $contextEntity->values();

            // Check if values expose an all() list
            if (
                $values !== null
                && \is_object($values)
                && method_exists($values, 'all')
            ) {
                // Flatten to a plain array for Antlers variables
                /** @var array<string, mixed> $out */
                $out = $values->all();

                // Unset local variables to free memory
                unset(
                    $values
                );

                return $out;
            }

            // Unset local variables to free memory
            unset(
                $values
            );
        }

        // Fall back to raw data() when values() is unavailable
        if (method_exists($contextEntity, 'data')) {
            // Read the raw data collection
            $data = $contextEntity->data();

            // Check if data expose an all() list
            if (
                $data !== null
                && \is_object($data)
                && method_exists($data, 'all')
            ) {
                // Flatten to a plain array for Antlers variables
                /** @var array<string, mixed> $out */
                $out = $data->all();

                // Unset local variables to free memory
                unset(
                    $data
                );

                return $out;
            }

            // Unset local variables to free memory
            unset(
                $data
            );
        }

        // Signal that no variable source was found
        return null;
    }

    /**
     * Replace raw storage with Statamic augmented values for blueprint fields.
     *
     * @param  Augmentable  $contextEntity  Entry or localized term with augmentation
     * @param  array<string, mixed>  $context  Variables from values() / data()
     * @return array<string, mixed> Context with overlay handles replaced when present
     */
    private function overlayAugmentedFieldTypeValuesForSchemaAntlersContext(
        Augmentable $contextEntity,
        array $context
    ): array {
        // Skip when the entity has no blueprint (partial test doubles)
        if (! method_exists($contextEntity, 'blueprint')) {
            return $context;
        }

        // Resolve the blueprint for field type inspection
        $blueprint = $contextEntity->blueprint();

        // Return unchanged when blueprint is missing
        if ($blueprint === null) {
            return $context;
        }

        /** @var Blueprint $blueprint */
        $blueprintFields = $blueprint->fields()->all();

        // Walk blueprint fields and overlay augmented values (skip recursion-prone types)
        foreach ($blueprintFields as $field) {
            /** @var Field $field */
            // Read the field type handle
            $type = $field->type();

            // Skip fieldtypes that must keep raw storage in schema Antlers context.
            // Field type handles are not numeric strings, so a loose comparison equals the strict one
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($type, self::SCHEMA_ANTLERS_CONTEXT_SKIP_AUGMENTATION_FIELD_TYPES, true)) {
                unset(
                    $field,
                    $type
                );

                continue;
            }

            // Read the field handle
            $rawHandle = $field->handle();
            $handle = \is_scalar($rawHandle) ? (string) $rawHandle : '';

            // Initialize overlay value placeholder for safe unset after try/catch
            $valueObj = null;

            // Attempt to augment this handle and replace the raw context entry
            try {
                // Resolve the augmented field Value from Statamic
                $valueObj = $contextEntity->augmentedValue($handle);

                // Replace raw storage when augmentation returns a Value instance. Any
                // other result throws on value() and keeps the raw value below.
                // A result that is not a Value throws on value(), and the catch below keeps the raw value, the same outcome as skipping the block
                // @pest-mutate-ignore: InstanceOfToTrue
                if ($valueObj instanceof Value) {
                    // Read the evaluated augmented PHP value (URL, models, etc.)
                    $resolved = $valueObj->value();

                    // Normalize Link fields to absolute URLs for JSON-LD (ArrayableLink
                    // string-casts to relative paths for same-site entries by default)
                    if ($type === 'link') {
                        $resolved = $this->normalizeLinkAugmentedValueForSchemaJsonLd(
                            $resolved
                        );
                    }

                    // Write the overlay value into the Antlers context bag
                    $context[$handle] = $resolved;

                    // Unset local variables to free memory
                    unset(
                        $resolved
                    );
                }
            } catch (\Throwable) {
                // Keep the raw context value when augmentation fails
            }

            // Unset local variables to free memory
            unset(
                $field,
                $rawHandle,
                $handle,
                $type,
                $valueObj
            );
        }

        // Unset local variables to free memory
        unset(
            $blueprint
        );

        return $context;
    }

    /**
     * Convert augmented Link field values to absolute URL strings for schema output.
     *
     * Statamic's ArrayableLink casts to the target entry's relative `url()` by
     * default. JSON-LD and canonical `@id` usage expect absolute URLs when the
     * link resolves to an entry, asset, or site-relative path.
     *
     * @param  mixed  $resolved  Value from `Value::value()` for a link field
     * @return mixed Absolute URL string when applicable, or the original value
     */
    private function normalizeLinkAugmentedValueForSchemaJsonLd(mixed $resolved): mixed
    {
        // Pass through non-Link augmented shapes unchanged
        if (! $resolved instanceof ArrayableLink) {
            return $resolved;
        }

        // Read the resolved redirect target (entry, asset, or scalar URL)
        $inner = $resolved->value();

        // Prefer the entry's absolute URL when the link targets a routable entry
        // (concrete Entry/Page: Statamic's Entry contract omits url/absoluteUrl)
        if ($inner instanceof EntryModel || $inner instanceof Page) {
            // Resolve the canonical absolute front URL for the linked entry or page
            $absolute = $inner->absoluteUrl();

            if (\is_string($absolute) && $absolute !== '') {
                unset(
                    $inner,
                    $resolved
                );

                return $absolute;
            }

            // Fall back to the relative URL string when absolute is unavailable
            $url = $resolved->url();
            $fallback = \is_scalar($url) ? (string) $url : '';

            unset(
                $inner,
                $resolved,
                $url
            );

            return $fallback;
        }

        // Prefer the asset's absolute URL when the link targets an asset
        if ($inner instanceof StatamicAsset) {
            // Resolve the asset's public absolute URL when exposed
            $absolute = $inner->absoluteUrl();

            if (\is_string($absolute) && $absolute !== '') {
                unset(
                    $inner,
                    $resolved
                );

                return $absolute;
            }

            // Fall back to the container-relative URL when absolute is unavailable
            $url = $resolved->url();
            $fallback = \is_scalar($url) ? (string) $url : '';

            unset(
                $inner,
                $resolved,
                $url
            );

            return $fallback;
        }

        unset(
            $inner
        );

        // Read the string URL from the ArrayableLink (plain URL or relative path)
        $rawUrl = $resolved->url();
        $url = \is_scalar($rawUrl) ? (string) $rawUrl : '';

        unset(
            $rawUrl,
            $resolved
        );

        // Resolve root-relative paths against the current site (same as permalink).
        // Anything else, an empty or an absolute HTTP(S) URL included, is returned
        // unchanged below.
        if (str_starts_with($url, '/')) {
            // Ask Statamic to prepend the active site URL
            $madeAbsolute = URL::makeAbsolute($url);

            if ($madeAbsolute !== '') {
                // Unset local variables to free up memory
                unset(
                    $url
                );

                return $madeAbsolute;
            }
        }

        return $url;
    }

    /**
     * Add `entry` so schema relationship resolution can anchor field reads when
     * Statamic `values()->all()` omits top-level `id`.
     *
     * @param  array<string, mixed>  $context  Flattened field bag.
     * @param  EntryContract|Term|null  $contextEntity  Source entity.
     * @return array<string, mixed> Context including `entry` when applicable.
     */
    private function applyScopedEntryAliasToSchemaAntlersContext(
        array $context,
        EntryContract|Term|null $contextEntity
    ): array {
        if ($contextEntity instanceof EntryContract) {
            $context['entry'] = $contextEntity;
        }

        return $context;
    }

    /**
     * Run terms-field hydration only for concrete types that expose augmented values.
     *
     * `Statamic\Contracts\Taxonomies\Term` and `Entry` contracts do not declare
     * `augmentedValue()`; `Statamic\Taxonomies\Term` (non-localized) has no
     * augmentation API. Skip hydration in those cases.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term from the route
     * @param  array<string, mixed>  $context  Variables from augmentation, values(), or data()
     * @return array<string, mixed> Context with terms fields hydrated when supported
     */
    private function hydrateTermsLikeFieldsIfSupportedForSchemaAntlersContext(
        EntryContract|Term $contextEntity,
        array $context
    ): array {
        // Check for a concrete entry or localized term before calling augmentation APIs
        if (
            $contextEntity instanceof EntryModel
            || $contextEntity instanceof LocalizedTerm
        ) {
            // Delegate to hydration that uses blueprint and augmentedValue
            return $this->hydrateTermsLikeFieldValuesForSchemaAntlersContext(
                $contextEntity,
                $context
            );
        }

        // Return context unchanged when the entity type cannot be augmented this way
        return $context;
    }

    /**
     * Swap list-of-slug or single-slug term field values for loaded Term models in
     * schema Antlers context.
     *
     * Flat context may still store terms fields as string lists. Antlers wraps each
     * scalar as `value`/`name` only, so `{{ title }}` inside the loop resolves to the
     * parent entry title. Hydrating from the field's Value + query builder fixes that.
     *
     * `max_items: 1` fields may persist as a single slug string (for example
     * `pronouns: she-her`); those are hydrated the same way as a one-element slug
     * list.
     *
     * @param  EntryModel|LocalizedTerm  $contextEntity  Entry or localized term with `blueprint()` and `augmentedValue()`
     * @param  array<string, mixed>  $context  Variables from augmentation, values(), or data()
     * @return array<string, mixed> Context with terms / terms_search_index fields hydrated
     */
    private function hydrateTermsLikeFieldValuesForSchemaAntlersContext(
        EntryModel|LocalizedTerm $contextEntity,
        array $context
    ): array {
        // Resolve the blueprint for field type inspection
        $blueprint = $contextEntity->blueprint();

        // Check if the blueprint is missing
        if ($blueprint === null) {
            return $context;
        }

        /** @var Blueprint $blueprint */
        $blueprintFields = $blueprint->fields()->all();

        // Walk blueprint fields for terms-like fieldtypes
        foreach ($blueprintFields as $field) {
            /** @var Field $field */
            // Read the field handle and fieldtype handle
            $rawHandle = $field->handle();
            $handle = \is_scalar($rawHandle) ? (string) $rawHandle : '';
            $type = $field->type();

            // Check if the field is not a terms or terms_search_index field
            if (! \in_array($type, ['terms', 'terms_search_index'], true)) {
                continue;
            }

            // Check if the context omits this handle
            if (! \array_key_exists($handle, $context)) {
                continue;
            }

            // Read the current context value for this field
            $present = $context[$handle];

            // Full-field augmentation may leave a query builder or a lone term instance
            if (Compare::isQueryBuilder($present)) {
                /** @var Builder $present */
                $context[$handle] = $present->get();

                continue;
            }

            if ($present instanceof Term) {
                $context[$handle] = collect([$present]);

                continue;
            }

            // Decide whether to hydrate from a slug list
            $hydrateFromSlugList = false;

            // Check for a non-empty list of raw slugs (not yet Term models)
            if (
                \is_array($present)
                && $present !== []
                && array_is_list($present)
            ) {
                // Read the first list element to detect prior hydration
                $first = $present[0];

                // Skip when terms are already augmentable objects
                if (
                    $first instanceof Augmentable
                ) {
                    continue;
                }

                // Mark slug list for hydration via augmented query
                $hydrateFromSlugList = true;
            }

            // Check for a single stored slug string (common when max_items is 1)
            $hydrateFromSingleSlug = \is_string($present) && trim($present) !== '';

            // Skip when neither list nor single-slug shape applies
            if (
                ! $hydrateFromSlugList
                && ! $hydrateFromSingleSlug
            ) {
                continue;
            }

            // Replace raw value with the augmented Term collection for Antlers loops
            $this->replaceTermsLikeFieldContextWithAugmentedTerms(
                $contextEntity,
                $handle,
                $context
            );
        }

        return $context;
    }

    /**
     * Assign context[field] to the Term collection from augmentedValue query get().
     *
     * @param  EntryModel|LocalizedTerm  $contextEntity  Entry or localized term
     * @param  string  $handle  Terms field handle
     * @param  array<string, mixed>  $context  Antlers context (modified in place)
     */
    private function replaceTermsLikeFieldContextWithAugmentedTerms(
        EntryModel|LocalizedTerm $contextEntity,
        string $handle,
        array &$context
    ): void {
        // Read the augmented Value wrapper (raw storage resolves to a term query)
        $valueObj = $contextEntity->augmentedValue($handle);

        // Check if the augmented value is not a Statamic Value
        if (! $valueObj instanceof Value) {
            return;
        }

        // Resolve the augmented field value (query, single term, or collection)
        $resolved = $valueObj->value();

        // Replace slugs with the ordered Term collection when augmentation is a query
        if (Compare::isQueryBuilder($resolved)) {
            /** @var Builder $resolved */
            $context[$handle] = $resolved->get();
        } elseif ($resolved instanceof Term) {
            // max_items: 1 terms fields augment to one Term via query->first(), not a
            // builder; wrap the lone term so `{{ handle }}` loops match multi-select shape
            $context[$handle] = collect([$resolved]);
        } elseif ($resolved === null) {
            // Use an empty list for an empty single-select field so Antlers loops are
            // valid (zero iterations)
            $context[$handle] = collect();
        } elseif ($resolved instanceof Collection) {
            // Keep augmented Collection instances as loopable context when present
            $context[$handle] = $resolved;
        }
    }

    /**
     * Add `permalink` and `url` to schema Antlers context when absent.
     *
     * Statamic augmented entry fields (e.g. permalink) are not always present
     * in merged `values()->all()` / `data()->all()`, but schema templates expect
     * the same flattened keys as front-end Antlers.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @param  array<string, mixed>  $context  Variables built from values or data
     * @return array<string, mixed> Context with optional URL aliases merged in
     */
    private function mergeCanonicalUrlKeysIntoSchemaAntlersContext(
        EntryContract|Term $contextEntity,
        array $context
    ): array {
        // Check if permalink is missing and absolute URL can be resolved
        if (
            ! \array_key_exists('permalink', $context)
            && method_exists($contextEntity, 'absoluteUrl')
        ) {
            // Resolve absolute URL for flattened `{{ permalink }}`
            $absoluteUrl = $contextEntity->absoluteUrl();

            // Check if the absolute URL is a non-empty string
            if (\is_string($absoluteUrl) && $absoluteUrl !== '') {
                // Expose permalink for schema property Antlers
                $context['permalink'] = $absoluteUrl;
            }

            // Unset local variables to free up memory
            unset(
                $absoluteUrl
            );
        }

        // Check if relative url is missing without clobbering a content field
        if (
            ! \array_key_exists('url', $context)
            && method_exists($contextEntity, 'url')
        ) {
            // Resolve relative URL for flattened `{{ url }}`
            $relativeUrl = $contextEntity->url();

            // Check if the relative URL is a non-empty string
            if (\is_string($relativeUrl) && $relativeUrl !== '') {
                // Expose url for schema property Antlers
                $context['url'] = $relativeUrl;
            }

            // Unset local variables to free up memory
            unset(
                $relativeUrl
            );
        }

        // Return context with merged URL keys
        return $context;
    }

    /**
     * Flatten entry or term fields for schema relationship Antlers (merged
     * values, terms hydration, selective Link-like augmentation, permalink/url).
     *
     * Relationship targets use this so loops such as `{{ pronouns }}` match
     * main schema property rendering. Includes an `entry` object alias for
     * entry-backed context.
     *
     * @param  EntryContract|Term  $contextEntity  Source entry or term
     * @return array<string, mixed> Variables for Antlers parsing
     */
    public function buildFlattenedSchemaAntlersContextFromDataObject(
        EntryContract|Term $contextEntity
    ): array {
        return $this->buildAntlersContextFromEntity($contextEntity);
    }
}
