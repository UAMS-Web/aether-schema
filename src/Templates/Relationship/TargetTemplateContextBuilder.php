<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Collection;
use Statamic\Assets\Asset;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Data\AugmentedCollection;
use Statamic\Fields\Value;
use Statamic\Globals\Variables;
use Statamic\Sites\Site;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Builds the Antlers context a target is expanded with: the entity, term or asset data, the
 * augmented asset fields, and the source context merged into it.
 */
final class TargetTemplateContextBuilder
{
    public function __construct(
        private readonly SchemaOutputService $schemaOutputService,
    ) {}

    /**
     * Build template context values for a target entity.
     *
     * @param  mixed  $entity  Target entity.
     * @return array<string, mixed> Antlers context values.
     */
    private function buildTemplateContextForEntity(
        mixed $entity
    ): array {
        // ---
        // Reuse dedicated asset context builder for assets
        // ---

        // Check if the entity is an instance of Asset
        if ($entity instanceof Asset) {
            // Build the template context for the asset
            return $this->buildTemplateContextForAsset($entity);
        }

        // ---
        // Build context from entry values
        // ---

        // Check if the entity is an instance of EntryContract
        if ($entity instanceof EntryContract) {
            // Build the same flattened Antlers bag as main schema (values(),
            // terms hydration, permalink/url)
            $data = $this->schemaOutputService
                ->buildFlattenedSchemaAntlersContextFromDataObject($entity);

            // Add the entry object so templates can use `{{ entry }}` when needed
            $data['entry'] = $entity;

            // Return the template context
            return $data;
        }

        // ---
        // Build context from taxonomy term values
        // ---

        // Check if the entity is an instance of TaxonomyTerm
        if ($entity instanceof TaxonomyTerm) {
            // Build the template context for the taxonomy term
            /** @var LocalizedTerm|null $localized */
            $localized = $entity->inDefaultLocale();

            // Get the data from the localized term
            /** @var array<string, mixed> $data */
            $data = [];

            if ($localized !== null) {
                /** @var Collection<string, mixed> $localizedData */
                $localizedData = $localized->data();
                $data = $localizedData->all();
            }

            // Add the localized term to the context as 'term'
            $data['term'] = $localized;

            // Return the template context
            return $data;
        }

        // ---
        // Build context from localized taxonomy term values
        // ---

        // Check if the entity is an instance of LocalizedTerm
        if ($entity instanceof LocalizedTerm) {
            // Build the template context for the localized term
            /** @var Collection<string, mixed> $localizedData */
            $localizedData = $entity->data();
            $data = $localizedData->all();

            // Add the localized term to the context as 'term'
            $data['term'] = $entity;

            // Return the template context
            return $data;
        }

        // ---
        // Build context from globals variable values
        // ---

        // Check if the entity is an instance of Variables
        if ($entity instanceof Variables) {
            // Get the data from the globals variables
            /** @var Collection<string, mixed> $variablesData */
            $variablesData = $entity->data();
            $data = $variablesData->all();

            // Add the globals variables to the context as 'global'
            $data['global'] = $entity;

            // Return the template context
            return $data;
        }

        // Return empty context for unsupported entity types
        return [];
    }

    /**
     * Build per-asset Antlers context for schema template evaluation.
     *
     * @param  Asset  $asset  Target asset.
     * @return array<string, mixed> Asset Antlers context.
     */
    private function buildTemplateContextForAsset(
        Asset $asset
    ): array {
        // Initialize context array
        $context = [];

        // Attempt to include custom asset data fields
        try {
            // Get the data from the asset (a collection, empty when the asset has none)
            /** @var Collection<string, mixed> $assetData */
            $assetData = $asset->data();
            $context = $assetData->all();
        } catch (\Throwable $throwable) {
            // Unset the exception to free memory
            unset(
                $throwable
            );
        }

        // Merge computed and blueprint-backed augmented fields into context
        $context = $this->mergeAssetAugmentedFieldsIntoContext(
            $asset,
            $context
        );

        // Define scalar metadata fields to project into context
        $scalarMetadata = [
            'size' => 'size',
            'last_modified' => 'lastModified',
            'width' => 'width',
            'height' => 'height',
            'mime_type' => 'mimeType',
            'duration' => 'duration',
            'bitrate' => 'bitrate',
        ];

        // ---
        // Read each scalar metadata value when available
        // ---

        // Loop through each scalar metadata
        foreach ($scalarMetadata as $contextKey => $methodName) {
            // Attempt to read the scalar metadata value
            try {
                // Read the scalar metadata value. `bitrate` resolves through the
                // asset metadata/augmentation seam, which PHPStan cannot see on
                // the declared Asset type.
                $value = $asset->{$methodName}(); // @phpstan-ignore method.notFound
            } catch (\Throwable $exception) {
                // Unset the exception to free memory
                unset(
                    $exception
                );

                // Continue to the next scalar metadata
                continue;
            }

            // Add the scalar metadata value to the context
            $context[$contextKey] = $value;

            // Unset the value to free memory
            unset(
                $value
            );
        }

        // Add direct reference to the current asset
        $context['asset'] = $asset;

        // Add absolute URL alias for template convenience
        $context['absolute_url'] = $asset->absoluteUrl();

        // Add relative URL alias for template convenience
        $context['url'] = null;

        // Add permalink alias so asset can be primary template context
        $context['permalink'] = \is_string($context['absolute_url']) && $context['absolute_url'] !== ''
            ? $context['absolute_url']
            : $context['url'];

        // Return context array
        return $context;
    }

    /**
     * Merge augmented asset keys into the Antlers template context.
     *
     * @param  Asset  $asset  Target asset.
     * @param  array<string, mixed>  $context  Current asset template context.
     * @return array<string, mixed> Context merged with augmented key values.
     */
    private function mergeAssetAugmentedFieldsIntoContext(
        Asset $asset,
        array $context
    ): array {
        // Attempt to resolve the augmented asset payload
        try {
            // Read the augmented asset instance
            $augmented = $asset->augmented();
        } catch (\Throwable $throwable) {
            // Unset the exception to free memory
            unset(
                $throwable
            );

            // Return context unchanged when augmented payload is unavailable
            return $context;
        }

        // Attempt to read all augmented values
        try {
            // Read full augmented payload for this asset
            $augmentedValues = $augmented->all();
        } catch (\Throwable $throwable) {
            // Unset local variables to free memory
            unset(
                $augmented,
                $throwable
            );

            // Return context unchanged when augmented values cannot be read
            return $context;
        }

        // Normalize augmented values into a plain array
        $normalizedValues = [];

        // Check if augmented values are already a plain array
        if (\is_array($augmentedValues)) {
            // Use augmented values as-is when they are already an array
            $normalizedValues = $augmentedValues;
        }

        // Check if augmented values expose an all() method (AugmentedCollection)
        if (
            \is_object($augmentedValues)
            && method_exists($augmentedValues, 'all')
        ) {
            // Read the underlying array from the augmented collection object
            /** @var AugmentedCollection $augmentedValues */
            $collectionValues = $augmentedValues->all();

            // AugmentedCollection::all() already returns a plain array
            $normalizedValues = $collectionValues;

            // Unset collection values to free memory
            unset(
                $collectionValues
            );
        }

        // Loop through each augmented key/value pair and merge into context
        foreach ($normalizedValues as $augmentedKey => $augmentedValue) {
            // Check if the current augmented key is a non-empty string
            if (! \is_string($augmentedKey)) {
                // Continue to the next augmented key
                continue;
            }

            if ($augmentedKey === '') {
                // Continue to the next augmented key
                continue;
            }

            // Unwrap Statamic Value instances to plain PHP values
            if ($augmentedValue instanceof Value) {
                // Resolve the raw value from the Statamic Value wrapper
                $augmentedValue = $augmentedValue->value();
            }

            // Merge the resolved augmented value into context under the same key
            $context[$augmentedKey] = $augmentedValue;

            // Unset per-iteration variables to free memory
            unset(
                $augmentedValue,
                $augmentedKey
            );
        }

        // Unset local variables to free memory
        unset(
            $augmented,
            $augmentedValues,
            $normalizedValues
        );

        // Return context merged with augmented values
        return $context;
    }

    /**
     * Merge source entry/term context into target template context with prefixes.
     *
     * @param  array<string, mixed>  $targetTemplateContext  Target-derived template context.
     * @param  EntryContract|TermContract|null  $sourceContextEntity  Primary source context entity.
     * @return array<string, mixed> Merged template context.
     */
    private function mergeSourceContextIntoTemplateContext(
        array $targetTemplateContext,
        EntryContract|TermContract|null $sourceContextEntity
    ): array {
        // Check if no source context entity is available
        if ($sourceContextEntity === null) {
            // Return target context unchanged
            return $targetTemplateContext;
        }

        // Build source context payload with explicit prefixes
        $sourceContext = [];

        // Add source entry object when available
        if ($sourceContextEntity instanceof EntryContract) {
            $sourceContext['source_entry'] = $sourceContextEntity;
        }

        // Add source term object when available
        if ($sourceContextEntity instanceof TermContract) {
            $sourceContext['source_term'] = $sourceContextEntity;
        }

        // Resolve source site handle for explicit site-scoped template lookups
        $sourceSite = $this->resolveSourceSiteHandle($sourceContextEntity);

        // Check if a source site handle is available
        if ($sourceSite !== null) {
            // Add source site handle to merged context
            $sourceContext['source_site'] = $sourceSite;
        }

        // Return merged context preserving target-first key semantics
        return [
            ...$targetTemplateContext,
            ...$sourceContext,
        ];
    }

    /**
     * Resolve source site handle from entry or term context entity.
     *
     * @param  EntryContract|TermContract  $sourceContextEntity  Source context entity.
     * @return string|null Source site handle, or null.
     */
    private function resolveSourceSiteHandle(
        EntryContract|TermContract $sourceContextEntity
    ): ?string {
        // Check if source context is an entry with a site method
        if (
            $sourceContextEntity instanceof EntryContract
            && method_exists($sourceContextEntity, 'site')
        ) {
            // Read the entry site object
            /** @var Site|null $site */
            $site = $sourceContextEntity->site();

            // Check if the site object has a handle method
            if ($site !== null) {
                // Read the site handle value
                $siteHandle = $site->handle();

                // Check if site handle is a non-empty string
                if (
                    \is_string($siteHandle)
                    && $siteHandle !== ''
                ) {
                    // Return the resolved entry site handle
                    return $siteHandle;
                }
            }
        }

        // Check if source context is a term with an inDefaultLocale method
        // Only terms have inDefaultLocale(), and the parameter is an entry or a term.
        // @pest-mutate-ignore: InstanceOfToTrue
        if (
            $sourceContextEntity instanceof TermContract
            && method_exists($sourceContextEntity, 'inDefaultLocale')
        ) {
            // Read the localized term instance
            /** @var LocalizedTerm|null $localizedTerm */
            $localizedTerm = $sourceContextEntity->inDefaultLocale();

            // Resolve the localized term site when present
            if ($localizedTerm !== null) {
                // Read the localized term site object
                /** @var Site|null $site */
                $site = $localizedTerm->site();

                // Check if the site object has a handle method
                if ($site !== null) {
                    // Read the site handle value
                    $siteHandle = $site->handle();

                    // Check if site handle is a non-empty string
                    if (
                        \is_string($siteHandle)
                        && $siteHandle !== ''
                    ) {
                        // Return the resolved term site handle
                        return $siteHandle;
                    }
                }
            }
        }

        // Return null when no source site handle can be resolved
        return null;
    }

    /**
     * Build the full target template context and context entity for a node build.
     *
     * Deferred out of the target loop preamble so fragment cache hits skip the
     * per-target blueprint augmentation entirely.
     *
     * @param  mixed  $targetEntity  Resolved relationship target
     * @param  array<string, mixed>  $targetTemplateContextOverrides  Row-level overrides
     * @param  bool  $mergeSourceContext  Whether to merge source_entry/source_term
     * @param  EntryContract|TermContract|null  $contextEntity  Primary route/context entity
     * @return array{context: array<string, mixed>, entity: EntryContract|TermContract|null}
     */
    public function prepareTargetTemplateContextForBuild(
        mixed $targetEntity,
        array $targetTemplateContextOverrides,
        bool $mergeSourceContext,
        EntryContract|TermContract|null $contextEntity
    ): array {
        // Build Antlers context values specific to the current target
        $targetTemplateContext = $this->buildTemplateContextForEntity($targetEntity);

        // Merge source context values so primary entry/term fields remain available
        if ($mergeSourceContext) {
            $targetTemplateContext = $this->mergeSourceContextIntoTemplateContext(
                $targetTemplateContext,
                $contextEntity
            );
        }

        // Check if target template context overrides are present
        if ($targetTemplateContextOverrides !== []) {
            // Merge target template context overrides into computed entity context
            $targetTemplateContext = [
                ...$targetTemplateContext,
                ...$targetTemplateContextOverrides,
            ];
        }

        // Resolve the context entity used for schema template evaluation
        return [
            'context' => $targetTemplateContext,
            'entity' => $this->resolveTemplateContextEntityForTarget(
                $targetEntity,
                $contextEntity
            ),
        ];
    }

    /**
     * Resolve template context entity for schema property evaluation.
     *
     * @param  mixed  $target  Target entity.
     * @param  EntryContract|TermContract|null  $defaultContextEntity  Fallback context.
     * @return EntryContract|TermContract|null Context entity for template evaluation.
     */
    public function resolveTemplateContextEntityForTarget(
        mixed $target,
        EntryContract|TermContract|null $defaultContextEntity
    ): EntryContract|TermContract|null {
        // Check if the target is an asset
        if ($target instanceof Asset) {
            // Return null so asset templates evaluate with asset-only base context
            return null;
        }

        // Check if the target is an instance of EntryContract
        if ($target instanceof EntryContract) {
            // Return the target immediately (i.e., use the target directly)
            return $target;
        }

        // Check if the target is an instance of TaxonomyTerm
        if ($target instanceof TaxonomyTerm) {
            // Return the target immediately (i.e., use the target directly)
            return $target;
        }

        // Check if the target is an instance of LocalizedTerm
        if ($target instanceof LocalizedTerm) {
            // Get the term from the localized term
            $term = $target->term();

            // ---
            // Return the term if it is an instance of TaxonomyTerm, otherwise return the
            // default context entity (i.e., no term can be resolved)
            // ---
            return $term instanceof TaxonomyTerm ? $term : $defaultContextEntity;
        }

        // Fall back to current context entity for non entry/term targets
        return $defaultContextEntity;
    }

    /**
     * Whether the relationship target is the primary route/context entity itself.
     *
     * @param  mixed  $targetEntity  Resolved relationship target
     * @param  EntryContract|TermContract|null  $contextEntity  Primary route/context entity
     */
    public function targetEntityIsContextEntity(
        mixed $targetEntity,
        EntryContract|TermContract|null $contextEntity
    ): bool {
        // A missing context entity can never match a target
        if ($contextEntity === null || ! \is_object($targetEntity)) {
            return false;
        }

        // Same instance is always the same entity
        if ($targetEntity === $contextEntity) {
            return true;
        }

        // Compare by id when both sides expose one
        if (
            method_exists($targetEntity, 'id')
            && method_exists($contextEntity, 'id')
        ) {
            $targetId = $targetEntity->id();
            $contextId = $contextEntity->id();

            return \is_string($targetId)
                && $targetId !== ''
                && $targetId === $contextId;
        }

        // Treat other shapes as distinct entities
        return false;
    }
}
