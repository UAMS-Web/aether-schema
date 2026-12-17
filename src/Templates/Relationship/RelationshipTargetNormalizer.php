<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Database\QueryException;
use Statamic\Assets\Asset;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Collection;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Term;
use Statamic\Fields\Value;
use Statamic\Globals\Variables;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;

/**
 * Turns raw relationship values into the entries, terms, assets and global variable sets the
 * resolver builds nodes for, checking each against the collection, taxonomy or container it
 * must belong to.
 */
final class RelationshipTargetNormalizer
{
    /**
     * Normalize a context type parameter.
     *
     * @param  mixed  $rawType  Raw context value.
     * @param  array<int, string>  $allowed  Allowed values.
     * @return string|null Normalized type or null.
     */
    public function normalizeContextType(
        mixed $rawType,
        array $allowed
    ): ?string {
        // Normalize to lowercase string for matching (null and the empty string
        // are never in the allowed list)
        $type = \is_string($rawType) ? strtolower(trim($rawType)) : null;

        // Check if the type is in the allowed list
        // $type is a string or null and the allowed names are words, so a loose match agrees.
        // @pest-mutate-ignore: TrueToFalse
        if (\in_array($type, $allowed, true)) {
            // Return the type
            return $type;
        }

        // Return null to signal the type is not allowed
        return null;
    }

    /**
     * Normalize an item to an entity by an explicit context type.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string  $contextType  Entity context type.
     * @param  string|null  $scope  Optional context scope.
     * @return mixed Normalized entity object, or null.
     */
    public function normalizeToEntityByContextType(
        mixed $item,
        string $contextType,
        ?string $scope
    ): mixed {
        // Resolve entity based on explicit context type
        return match ($contextType) {
            'entries' => $this->normalizeToEntry($item, $scope),
            'terms' => $this->normalizeToTerm($item, $scope),
            'assets' => $this->normalizeToAsset($item, $scope),
            'globals' => $this->normalizeToGlobalVariables($item, $scope),
            default => null,
        };
    }

    /**
     * Normalize an item to any supported entity type.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $scope  Optional scope.
     * @return mixed Normalized entity object, or null.
     */
    public function normalizeToAnySupportedEntity(
        mixed $item,
        ?string $scope = null
    ): mixed {
        // Check if the item is an already supported entity object
        if (
            $item instanceof EntryContract
            || $item instanceof TaxonomyTerm
            || $item instanceof LocalizedTerm
            || $item instanceof Asset
            || $item instanceof Variables
        ) {
            // Return the item immediately
            return $item;
        }

        // ---
        // Attempt entry normalization
        // ---

        // Check if the item can be normalized to an entry
        $entry = $this->normalizeToEntry($item, $scope);

        // Check if the entry is not null
        if ($entry instanceof EntryContract) {
            // Return the entry immediately
            return $entry;
        }

        // ---
        // Attempt asset normalization
        // ---

        // Check if the item can be normalized to an asset
        $asset = $this->normalizeToAsset($item, $scope);

        // Check if the asset is not null
        if ($asset instanceof Asset) {
            // Return the asset immediately
            return $asset;
        }

        // ---
        // Attempt term normalization
        // ---

        // Check if the item can be normalized to a term
        $term = $this->normalizeToTerm($item, $scope);

        // Return the term immediately
        return $term;
    }

    /**
     * Normalize one target item into entity + optional template context.
     *
     * @param  mixed  $target  Raw target value or structured target payload.
     * @return array{entity: mixed, template_context: array<string, mixed>} Normalized target payload.
     */
    public function normalizeResolvedTarget(
        mixed $target
    ): array {
        // Check if target is not a structured payload
        if (
            ! \is_array($target)
            || ! \array_key_exists('entity', $target)
        ) {
            // Return plain entity payload with no template context overrides
            return [
                'entity' => $target,
                'template_context' => [],
            ];
        }

        // Extract template context from structured payload when present
        /** @var array<string, mixed> $templateContext */
        $templateContext = \is_array($target['template_context'] ?? null)
            ? $target['template_context']
            : [];

        // Return structured entity payload with optional template context overrides
        return [
            'entity' => $target['entity'],
            'template_context' => $templateContext,
        ];
    }

    /**
     * Normalize one relation item to an entry.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $collection  Optional collection scope.
     * @return EntryContract|null Normalized entry.
     */
    private function normalizeToEntry(
        mixed $item,
        ?string $collection
    ): ?EntryContract {
        // Check if the item is an instance of Value
        if ($item instanceof Value) {
            // Unwrap the Value instance to the underlying stored value
            $item = $item->value();
        }

        // Check if the item is an instance of EntryContract
        if ($item instanceof EntryContract) {
            // ---
            // Return the item if it matches the collection scope, otherwise return null
            // (i.e., no entry can be resolved)
            // ---
            return $this->entryMatchesCollection($item, $collection) ? $item : null;
        }

        // ---
        // Resolve string ids via entry facade
        // ---

        // Check if the item is a string and not empty
        if (
            \is_string($item)
            && $item !== ''
        ) {
            // Find the entry by the item id
            $entry = EntryFacade::find($item);

            // ---
            // Return the entry if it is an instance of EntryContract and matches the
            // collection scope, otherwise return null (i.e., no entry can be resolved)
            // ---
            return $entry instanceof EntryContract && $this->entryMatchesCollection($entry, $collection)
                ? $entry
                : null;
        }

        // ---
        // Resolve arrays with explicit id key
        // ---

        // Check if the item is an array and has an id key
        if (
            \is_array($item)
            && \is_string($item['id'] ?? null)
            && $item['id'] !== ''
        ) {
            // Find the entry by the item id
            $entry = EntryFacade::find($item['id']);

            // ---
            // Return the entry if it is an instance of EntryContract and matches the
            // collection scope, otherwise return null (i.e., no entry can be resolved)
            // ---
            return $entry instanceof EntryContract && $this->entryMatchesCollection($entry, $collection)
                ? $entry
                : null;
        }

        // Return null when entry cannot be resolved
        return null;
    }

    /**
     * Check if an entry matches optional collection scope.
     *
     * The scope may name several collections separated by `|`, as a template does where a
     * field offers both `subject_matter` and `clinical_specializations`.
     *
     * @param  EntryContract  $entry  Entry to inspect.
     * @param  string|null  $collection  Optional collection handle, or several joined by `|`.
     * @return bool True when scope is not set or matches.
     */
    private function entryMatchesCollection(
        EntryContract $entry,
        ?string $collection
    ): bool {
        // Check if the collection is not a string or is an empty string
        if (
            ! \is_string($collection)
            || $collection === ''
        ) {
            // Return true (i.e., accept all entries when no collection filter is configured)
            return true;
        }

        // Check whether the entry supports collection access
        if (! method_exists($entry, 'collection')) {
            // ---
            // Return false (i.e., do not accept entries when collection access is not
            // supported)
            // ---
            return false;
        }

        // Resolve the entry collection value
        /** @var Collection|null $entryCollection */
        $entryCollection = $entry->collection();

        // Compare entry collection handle against each requested collection
        return \in_array(
            $entryCollection?->handle(),
            array_map(trim(...), explode('|', $collection)),
            true
        );
    }

    /**
     * Normalize one relation item to a taxonomy term.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $taxonomy  Optional taxonomy scope.
     * @return TaxonomyTerm|null Normalized term.
     */
    public function normalizeToTerm(
        mixed $item,
        ?string $taxonomy
    ): ?TaxonomyTerm {
        // Try each taxonomy when the scope lists several handles (e.g. audio_series|video_series)
        if (
            \is_string($taxonomy)
            && str_contains($taxonomy, '|')
        ) {
            // Split pipe-separated taxonomy handles
            $taxonomyPieces = explode(
                '|',
                $taxonomy
            );

            // Attempt normalization against each taxonomy handle in order
            foreach ($taxonomyPieces as $taxonomyPiece) {
                // Trim whitespace from the taxonomy piece
                $taxonomyTrimmed = trim($taxonomyPiece);

                // Skip empty pieces
                if ($taxonomyTrimmed === '') {
                    unset(
                        $taxonomyPiece,
                        $taxonomyTrimmed
                    );

                    continue;
                }

                // Resolve using this single taxonomy handle
                $resolvedPiece = $this->normalizeToTermForTaxonomy(
                    $item,
                    $taxonomyTrimmed
                );

                // Return the first successful resolution
                if ($resolvedPiece instanceof TaxonomyTerm) {
                    unset(
                        $taxonomyPiece,
                        $taxonomyPieces,
                        $taxonomyTrimmed
                    );

                    return $resolvedPiece;
                }

                unset(
                    $resolvedPiece,
                    $taxonomyPiece,
                    $taxonomyTrimmed
                );
            }

            unset($taxonomyPieces);

            // Return null when no listed taxonomy could normalize the item
            return null;
        }

        return $this->normalizeToTermForTaxonomy(
            $item,
            $taxonomy
        );
    }

    /**
     * Normalize one relation item to a taxonomy term within one taxonomy scope.
     *
     * Holds the single-scope half of {@see self::normalizeToTerm()}, which calls it
     * once per handle of a pipe-separated scope. It does not call back into
     * `normalizeToTerm()`, so a scope can never be split again.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $taxonomy  One taxonomy handle, or null for any taxonomy.
     * @return TaxonomyTerm|null Normalized term.
     */
    private function normalizeToTermForTaxonomy(
        mixed $item,
        ?string $taxonomy
    ): ?TaxonomyTerm {
        // Check if the item is an instance of Value
        if ($item instanceof Value) {
            // Unwrap the Value instance to the underlying stored value
            $item = $item->value();
        }

        // Check if the item is an instance of LocalizedTerm
        if ($item instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $item->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm and matches the taxonomy
            // scope, otherwise return null (i.e., no term can be resolved)
            // ---
            return $term instanceof TaxonomyTerm && $this->termMatchesTaxonomy($term, $taxonomy)
                ? $term
                : null;
        }

        // Check if the item is an instance of TaxonomyTerm
        if ($item instanceof TaxonomyTerm) {
            // ---
            // Return the item if it matches the taxonomy scope, otherwise return null
            // (i.e., no term can be resolved)
            // ---
            return $this->termMatchesTaxonomy($item, $taxonomy) ? $item : null;
        }

        // Check if the item is an array and has a slug key
        if (
            \is_array($item)
            && \is_string($item['slug'] ?? null)
            && $item['slug'] !== ''
            && \is_string($taxonomy)
            && $taxonomy !== ''
        ) {
            // Resolve the term by the taxonomy and slug
            return $this->findTaxonomyTermById(sprintf('%s::%s', $taxonomy, $item['slug']));
        }

        // ---
        // Resolve string ids/slugs
        // ---

        // Check if the item is a string and not empty
        if (\is_string($item) && $item !== '') {
            // Check if the item contains a double colon
            if (str_contains($item, '::')) {
                // Resolve the term by the item id
                return $this->findTaxonomyTermById($item);
            }

            // Check if the taxonomy is a string and not empty
            if (
                \is_string($taxonomy)
                && $taxonomy !== ''
            ) {
                // Resolve the term by the taxonomy and item
                return $this->findTaxonomyTermById(sprintf('%s::%s', $taxonomy, $item));
            }
        }

        // Return null when term cannot be resolved
        return null;
    }

    /**
     * Check if a term matches optional taxonomy scope.
     *
     * @param  TaxonomyTerm  $term  Term to inspect.
     * @param  string|null  $taxonomy  Optional taxonomy handle.
     * @return bool True when scope is not set or matches.
     */
    private function termMatchesTaxonomy(
        TaxonomyTerm $term,
        ?string $taxonomy
    ): bool {
        // Check if the taxonomy is not a string or is an empty string
        if (
            ! \is_string($taxonomy)
            || $taxonomy === ''
        ) {
            // Return true (i.e., accept all terms when no taxonomy filter is configured)
            return true;
        }

        // Compare term taxonomy handle with filter
        /** @var Taxonomy $termTaxonomy */
        $termTaxonomy = $term->taxonomy();

        return $termTaxonomy->handle() === $taxonomy;
    }

    /**
     * Resolve a taxonomy term by id and normalize localized wrappers.
     *
     * @param  string  $termId  taxonomy::slug id.
     * @return TaxonomyTerm|null Resolved term.
     */
    private function findTaxonomyTermById(
        string $termId
    ): ?TaxonomyTerm {
        // Resolve term id through Statamic facade
        $found = Term::find($termId);

        // Check if the found term is an instance of LocalizedTerm
        if ($found instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $found->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm, otherwise return null
            // (i.e., no term can be resolved)
            // ---
            // LocalizedTerm::term() always holds a concrete Term, so the check never fails.
            // @pest-mutate-ignore: InstanceOfToTrue
            return $term instanceof TaxonomyTerm ? $term : null;
        }

        // Return concrete term model
        // Term::find() returns a localized term, a term or null, and the localized case
        // returned above, so the check never changes the result.
        // @pest-mutate-ignore: InstanceOfToTrue
        return $found instanceof TaxonomyTerm ? $found : null;
    }

    /**
     * Normalize one relation item to an asset.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $container  Optional asset container scope.
     * @return Asset|null Normalized asset.
     */
    private function normalizeToAsset(
        mixed $item,
        ?string $container
    ): ?Asset {
        // Check if the item is an instance of Value
        if ($item instanceof Value) {
            // Unwrap the Value instance to the underlying stored value
            $item = $item->value();
        }

        // Check if the item is an instance of Asset
        if ($item instanceof Asset) {
            // ---
            // Return the item if it matches the container scope, otherwise return null
            // (i.e., no asset can be resolved)
            // ---
            return $this->assetMatchesContainer($item, $container) ? $item : null;
        }

        // ---
        // Resolve string values to asset ids
        // ---

        // Check if the item is a string and not empty
        if (\is_string($item) && $item !== '') {
            // Find the asset by the item id
            $found = AssetFacade::find($item);

            // Check if the found asset is an instance of Asset
            if ($found instanceof Asset) {
                // ---
                // Return the found asset if it matches the container scope, otherwise return null
                // (i.e., no asset can be resolved)
                // ---
                return $this->assetMatchesContainer($found, $container) ? $found : null;
            }

            // Check if the item does not contain a double colon
            if (! str_contains($item, '::')) {
                // Resolve the qualified asset id from the path
                try {
                    $qualifiedId = $this->resolveQualifiedAssetIdFromPath($item);
                } catch (QueryException) {
                    // Treat missing metadata store as unresolved path so other normalizers can run
                    $qualifiedId = null;
                }

                // Check if the qualified id is not null
                if ($qualifiedId !== null) {
                    // Find the asset by the qualified id
                    $foundQualified = AssetFacade::find($qualifiedId);

                    // ---
                    // Check if the found qualified asset is an instance of Asset and matches the
                    // container scope
                    // ---
                    if (
                        $foundQualified instanceof Asset
                        && $this->assetMatchesContainer($foundQualified, $container)
                    ) {
                        // ---
                        // Return the found qualified asset if it matches the container scope, otherwise
                        // return null (i.e., no asset can be resolved)
                        // ---
                        return $foundQualified;
                    }
                }
            }
        }

        // Return null when asset cannot be resolved
        return null;
    }

    /**
     * Check if an asset matches optional container scope.
     *
     * @param  Asset  $asset  Asset to inspect.
     * @param  string|null  $container  Optional container handle.
     * @return bool True when scope is not set or matches.
     */
    private function assetMatchesContainer(
        Asset $asset,
        ?string $container
    ): bool {
        // Check if the container is not a string or is an empty string
        if (
            ! \is_string($container)
            || $container === ''
        ) {
            // Return true (i.e., accept all assets when no container filter is configured)
            return true;
        }

        // Compare asset container handle with filter
        return $asset->container()->handle() === $container;
    }

    /**
     * Normalize one relation item to globals variables.
     *
     * @param  mixed  $item  Raw relation item.
     * @param  string|null  $globalHandle  Optional global set handle.
     * @return Variables|null Normalized globals variables.
     */
    private function normalizeToGlobalVariables(
        mixed $item,
        ?string $globalHandle
    ): ?Variables {
        // Check if the item is an instance of Variables
        if ($item instanceof Variables) {
            // Return the item immediately
            return $item;
        }

        // ---
        // Resolve global handle from item or explicit scope
        // ---

        // Check if the global handle is a string and not empty
        $resolvedHandle = \is_string($globalHandle) && $globalHandle !== ''
            ? $globalHandle
            : (\is_string($item) ? $item : null);

        // Check if the resolved handle is not a string or is an empty string
        if (
            ! \is_string($resolvedHandle)
            || $resolvedHandle === ''
        ) {
            // Return null to signal that no global handle is available
            return null;
        }

        // ---
        // Resolve the global set by handle
        // ---

        // Resolve the global set by handle
        $set = GlobalSet::findByHandle($resolvedHandle);

        // Check if the global set is not found
        if ($set === null) {
            // Return null to signal that no global set can be resolved
            return null;
        }

        // Return current-site variables for the resolved global set
        $variables = $set->inCurrentSite();

        // inCurrentSite() returns Variables or null, so the check never changes the result.
        // @pest-mutate-ignore: InstanceOfToTrue
        return $variables instanceof Variables ? $variables : null;
    }

    /**
     * Resolve a container-qualified asset id from a path-only reference.
     *
     * @param  string  $path  Asset path.
     * @return string|null Qualified asset id.
     */
    private function resolveQualifiedAssetIdFromPath(
        string $path
    ): ?string {
        // Ask the host which container holds the path; with no index bound, none does
        $container = app()->bound(AssetPathIndex::class)
            ? app(AssetPathIndex::class)->containerForPath($path)
            : null;

        // Return null to signal that no qualified asset id can be resolved
        if ($container === null || $container === '') {
            return null;
        }

        // Build qualified asset id
        return sprintf('%s::%s', $container, $path);
    }
}
