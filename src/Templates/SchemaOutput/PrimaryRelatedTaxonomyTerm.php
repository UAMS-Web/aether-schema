<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Statamic\Fields\Value;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Resolves the primary related taxonomy term from the live overlay of a
 * `schema_template_node` snapshot and exposes it to nested property templates.
 */
class PrimaryRelatedTaxonomyTerm
{
    public function __construct(
        private readonly AntlersContextBuilder $contextBuilder,
    ) {}

    /**
     * When nested schema property Antlers runs with a non-empty overlay (for
     * example `schema_template_node` snapshot keys), expose the first taxonomy
     * term as a {@see Fluent} flattening (or a Mockery {@see LocalizedTerm} double
     * unchanged) under {@see SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM}.
     *
     * @param  array<string, mixed>  $context  Merged Antlers context after slug hydration
     * @param  array<string, mixed>  $antlersContext  Keys supplied by the caller overlay
     * @return array<string, mixed> Context possibly including
     *                              {@see SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM}
     */
    public function injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(
        array $context,
        array $antlersContext
    ): array {
        // Resolve the first taxonomy term implied by overlay keys and merged values
        $taxonomyTerm = $this->resolveSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(
            $context,
            $antlersContext
        );

        // Return the context unchanged when no overlay-driven term exists
        if (! $taxonomyTerm instanceof TaxonomyTerm) {
            unset($taxonomyTerm);

            return $context;
        }

        // Prefer default-locale term presentation for Antlers field reads
        $localized = $taxonomyTerm->inDefaultLocale();

        // Expose the primary term as a {@see Fluent} built from the same flattened,
        // terms-hydrated bag as {@see buildFlattenedSchemaAntlersContextFromDataObject}
        // so `schema_primary_related_taxonomy_term.audience` (and other dot paths)
        // loop and stringify like normal entry Antlers. Mockery {@see LocalizedTerm}
        // doubles keep the raw instance so unit tests do not require a full Stache term.
        if (
            $localized instanceof LocalizedTerm
            && $localized::class === LocalizedTerm::class
        ) {
            $context[SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM] = new Fluent(
                $this->contextBuilder->buildFlattenedSchemaAntlersContextFromDataObject($localized)
            );
        } else {
            $context[SchemaOutputService::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM] = $localized;
        }

        unset(
            $localized,
            $taxonomyTerm
        );

        return $context;
    }

    /**
     * Pick the first {@see TaxonomyTerm} from merged context using overlay key order.
     *
     * Overlay keys are sorted lexicographically; the first key whose merged value
     * resolves to a taxonomy term (or a non-empty collection of terms) wins. This
     * avoids hardcoding any one replicator or taxonomy field handle in templates.
     *
     * @param  array<string, mixed>  $context  Merged Antlers context after slug hydration
     * @param  array<string, mixed>  $antlersContext  Keys supplied by the caller overlay
     */
    private function resolveSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(
        array $context,
        array $antlersContext
    ): ?TaxonomyTerm {
        // Collect overlay keys in deterministic lexicographic order
        $overlayKeys = array_keys($antlersContext);
        sort($overlayKeys, SORT_STRING);

        foreach ($overlayKeys as $overlayKey) {
            if ($overlayKey === '') {
                unset($overlayKey);

                continue;
            }

            // Skip reserved keys so emit maps and instance index never compete
            // An overlay key is never a numeric string equal to a reserved key, so a loose comparison equals the strict one
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($overlayKey, SchemaOutputService::RESERVED_ANTLERS_OVERLAY_KEYS, true)) {
                unset($overlayKey);

                continue;
            }

            // Require the merged bag to carry a value for this overlay handle
            if (! \array_key_exists($overlayKey, $context)) {
                unset($overlayKey);

                continue;
            }

            // Unwrap a single taxonomy term from the merged value at this handle
            $taxonomyTerm = $this->unwrapFirstTaxonomyTermFromSchemaContextValue(
                $context[$overlayKey]
            );

            if ($taxonomyTerm instanceof TaxonomyTerm) {
                $resolvedTerm = $taxonomyTerm;
                unset(
                    $overlayKeys,
                    $overlayKey,
                    $taxonomyTerm
                );

                return $resolvedTerm;
            }

            unset(
                $overlayKey,
                $taxonomyTerm
            );
        }

        unset($overlayKeys);

        return null;
    }

    /**
     * Extract the first {@see TaxonomyTerm} from a hydrated terms value.
     *
     * @param  mixed  $value  Augmented terms collection, {@see LocalizedTerm}, or term
     */
    private function unwrapFirstTaxonomyTermFromSchemaContextValue(
        mixed $value
    ): ?TaxonomyTerm {
        if ($value instanceof Value) {
            // Augmenting a terms value reads each term from the Stache, and the same
            // Value is offered once per property that reads the overlay
            $value = RenderScopedMemo::rememberFor(
                $value,
                'augmented_value',
                fn (): mixed => $value->value()
            );
        }

        if ($value instanceof TaxonomyTerm) {
            return $value;
        }

        if ($value instanceof LocalizedTerm) {
            $term = $value->term();

            return $term instanceof TaxonomyTerm
                ? $term
                : null;
        }

        if (
            $value instanceof Collection
            && $value->isNotEmpty()
        ) {
            $first = $value->first();

            if ($first instanceof Value) {
                $first = $first->value();
            }

            if ($first instanceof TaxonomyTerm) {
                return $first;
            }

            if ($first instanceof LocalizedTerm) {
                $term = $first->term();

                return $term instanceof TaxonomyTerm
                    ? $term
                    : null;
            }
        }

        return null;
    }
}
