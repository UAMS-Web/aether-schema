<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Closure;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry;
use Statamic\Facades\Parse;
use Statamic\View\Antlers\AntlersString;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

/**
 * Resolves the value of a schema property: its template rows (Antlers, entry references,
 * nested `thing_` nodes) and the merge of additive values.
 */
class PropertyValueResolver
{
    /**
     * @param  Closure  $nodeIds  `SchemaOutputService::entryIdToNodeId()`, injected because that member and this class call each other
     * @param  Closure(string, EntryContract|Term|null, array<int, string>, array<int, string>, array<int, string>, array<string, bool>, array<string, bool>, array<string, mixed>, SchemaTemplateInstanceWatermarkBag|null, string|null=): (array<string, mixed>|null)  $buildNode  `SchemaOutputService::schemaObjectEntryToNode()`, injected because that member and this class call each other
     */
    public function __construct(
        private readonly SchemaJsonLdAtIdDeduplication $jsonLdAtIdDeduplication,
        private readonly SchemaJsonLdSchemaObjectEmissionCoordinator $schemaObjectEmissionCoordinator,
        private readonly JsonLdCompositionProfiler $jsonLdCompositionProfiler,
        private readonly JsonLdBuildProgress $progress,
        private readonly AntlersTemplateReferences $templateReferences,
        private readonly TermsLikeBlueprintFields $termsFields,
        private readonly TermsLikeAugmentHydrator $termsAugment,
        private readonly EntriesFieldHydrator $entriesFields,
        private readonly AntlersContextBuilder $contextBuilder,
        private readonly PrimaryRelatedTaxonomyTerm $primaryTerm,
        private readonly EffectiveSchemaResolver $effectiveSchema,
        private readonly Closure $nodeIds,
        private readonly Closure $buildNode,
    ) {}

    /**
     * Resolve a schema property value from front matter to a JSON-LD value.
     *
     * Replicator rows are resolved per row (Antlers, Thing, boolean, or effective
     * string). All enabled rows are collected; one value is returned as-is, multiple
     * as array.
     *
     * @param  mixed  $value  Raw value (string, array of rows, or empty)
     * @param  EntryContract|Term|null  $contextEntity  Current entry/term for Antlers context
     * @param  array<int, string>  $graphEntryIds  Entry ids in the graph (use @id for these)
     * @param  array<int, string>  $visitedIds  Entry ids being built (avoid cycles)
     * @param  array<int, string>  $emittedEntryIds  Entry ids for which a full node was already output (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Node @id values already emitted (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @param  SchemaTemplateInstanceWatermarkBag|null  $templateInstanceWatermarkBag  Shared template instance allocator
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function resolvePropertyValue(
        mixed $value,
        EntryContract|Term|null $contextEntity = null,
        array $graphEntryIds = [],
        array $visitedIds = [],
        array &$emittedEntryIds = [],
        array &$emittedNodeIds = [],
        array &$materializedFullNodeAtIds = [],
        array $antlersContext = [],
        ?SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag = null
    ): string|int|float|bool|array|null {
        $this->progress->checkRebuildGeneration();

        if ($value === null || $value === '') {
            return null;
        }

        // ---
        // Unwrap group-like property (mode + value): disable → omit; inherit_custom
        // merges resolved parent base with child rows; else resolve inner value.
        // ---
        if ($this->effectiveSchema->isPropertyGroupValue($value)) {
            if ($value['mode'] === 'disable') {
                return null;
            }

            // Check if the mode is inherit_custom
            if ($value['mode'] === 'inherit_custom') {
                // Get the base raw value
                $baseRaw = $value['_inherit_base'] ?? null;

                // Get the rows value
                $rows = $value['value'] ?? [];

                // Normalize the rows value to an array
                $rows = \is_array($rows) ? $rows : [];

                // Resolve the base raw value and the rows value. Each resolves to null
                // when it is null, empty or an empty list.
                $baseResolved = $this->resolvePropertyValue(
                    $baseRaw,
                    $contextEntity,
                    $graphEntryIds,
                    $visitedIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $antlersContext,
                    $templateInstanceWatermarkBag
                );
                $addonResolved = $this->resolvePropertyValue(
                    $rows,
                    $contextEntity,
                    $graphEntryIds,
                    $visitedIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $antlersContext,
                    $templateInstanceWatermarkBag
                );

                // Merge the base resolved value and the addon resolved value
                $merged = $this->mergeAdditiveResolvedPropertyValues(
                    $baseResolved,
                    $addonResolved
                );

                return $merged;
            }

            $value = $value['value'] ?? [];
        }

        if (\is_array($value)) {
            // An empty list collects nothing and resolves to null below
            $collected = [];
            foreach ($value as $row) {
                $this->progress->checkRebuildGeneration();
                /** @var array<string, mixed> $row */
                $enabled = $row['enabled'] ?? true;
                if (! $enabled) {
                    continue;
                }

                $resolved = $this->resolveSingleReplicatorRowToValue(
                    $row,
                    $contextEntity,
                    $graphEntryIds,
                    $visitedIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $antlersContext,
                    $templateInstanceWatermarkBag
                );
                if ($resolved === null) {
                    continue;
                }

                if ($resolved === '') {
                    continue;
                }

                if (\is_array($resolved) && array_is_list($resolved)) {
                    foreach ($resolved as $item) {
                        if ($item !== null && $item !== '') {
                            $collected[] = $item;
                        }
                    }
                } else {
                    $collected[] = $resolved;
                }
            }

            if ($collected === []) {
                // Unset local variables to free up memory
                unset(
                    $collected,
                    $resolved,
                    $row
                );

                return null;
            }

            // Remove duplicate fragments (same string, same @id ref, etc.) in order
            $collected = $this->jsonLdAtIdDeduplication->dedupeResolvedPropertyList($collected);

            if (\count($collected) === 1) {
                /** @var string|int|float|bool|array<mixed>|null $out */
                $out = $collected[0];

                // Unset local variables to free up memory
                unset(
                    $collected,
                    $resolved,
                    $row
                );

                return $out;
            }

            // Unset local variables to free up memory
            unset(
                $resolved,
                $row
            );

            return $collected;
        }

        if (\is_scalar($value)) {
            return $value;
        }

        return null;
    }

    /**
     * Merge two resolved property values (inherited base plus locally added rows).
     *
     * @param  mixed  $a  First resolved fragment (scalar, list, or null)
     * @param  mixed  $b  Second resolved fragment (scalar, list, or null)
     * @return string|int|float|bool|array<array-key, mixed>|null Null when both sides are empty; a single scalar when the merge yields one item;
     *                                                            otherwise a list (inherited values first, then additive rows)
     */
    protected function mergeAdditiveResolvedPropertyValues(
        mixed $a,
        mixed $b
    ): string|int|float|bool|array|null {
        // Check if both values are null or empty. The condition is on one line so
        // that a line-coverage report attributes it (spread over nine lines, PCOV
        // reported its opening line as never executed under every operand pair).
        if (($a === null || $a === '') && ($b === null || $b === '')) {
            // Return null to signal no values are set and non-empty
            return null;
        }

        // Check if the first value is null or empty
        if (
            $a === null
            || $a === ''
        ) {
            // Return the second value
            /** @var string|int|float|bool|array<mixed>|null $b */
            return $b;
        }

        // Check if the second value is null or empty
        if (
            $b === null
            || $b === ''
        ) {
            // Return the first value
            /** @var string|int|float|bool|array<mixed>|null $a */
            return $a;
        }

        // Normalize the first fragment to a list for ordered concatenation
        $listA = $this->resolvedPropertyValueToList($a);

        // Normalize the second fragment to a list for ordered concatenation
        $listB = $this->resolvedPropertyValueToList($b);

        // Concatenate lists so inherited values precede locally added rows
        $merged = [
            ...$listA,
            ...$listB,
        ];

        // Drop duplicate values when base and rows resolve to the same output
        $merged = $this->jsonLdAtIdDeduplication->dedupeResolvedPropertyList($merged);

        // Check if the merged value is an empty array
        if ($merged === []) {
            // Return null to signal no values are set and non-empty
            return null;
        }

        // Check if the merged value is a single value
        if (\count($merged) === 1) {
            // Return the first value
            /** @var string|int|float|bool|array<mixed>|null $singleMerged */
            $singleMerged = $merged[0];

            return $singleMerged;
        }

        // Return the merged value
        return $merged;
    }

    /**
     * Normalize a resolved property value to a flat list for additive merging.
     *
     * @param  mixed  $value  Scalar or list-shaped array
     * @return array<int, mixed> Flat list of values
     */
    protected function resolvedPropertyValueToList(
        mixed $value
    ): array {
        // Check if the value is an array and is a list
        if (
            \is_array($value)
            && array_is_list($value)
        ) {
            // Return the value as-is
            return $value;
        }

        // Return the value as a one-element array
        return [$value];
    }

    /**
     * Resolve a single replicator row to a value or list of values.
     *
     * Antlers row: parsed string. Thing row: array of node(s) or @id ref(s).
     * Boolean row: bool. Other rows: scalar or stringified value.
     *
     * @param  array<string, mixed>  $row  One replicator row (type, value, enabled)
     * @param  EntryContract|Term|null  $contextEntity  Current entry/term for Antlers context
     * @param  array<int, string>  $graphEntryIds  Entry ids already in the graph
     * @param  array<int, string>  $visitedIds  Entry ids being built (avoid cycles)
     * @param  array<int, string>  $emittedEntryIds  Entry ids for which a full node was already output (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Node @id values already emitted (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @param  SchemaTemplateInstanceWatermarkBag|null  $templateInstanceWatermarkBag  Shared template instance allocator
     * @return string|int|float|bool|array<array-key, mixed>|null
     */
    public function resolveSingleReplicatorRowToValue(
        array $row,
        EntryContract|Term|null $contextEntity,
        array $graphEntryIds,
        array $visitedIds,
        array &$emittedEntryIds = [],
        array &$emittedNodeIds = [],
        array &$materializedFullNodeAtIds = [],
        array $antlersContext = [],
        ?SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag = null
    ): string|int|float|bool|array|null {
        $rowType = $row['type'] ?? null;
        $val = $row['value'] ?? null;

        if ($rowType === 'antlers' && \is_array($val) && isset($val['code']) && \is_string($val['code'])) {
            $template = trim($val['code']);
            if ($template === '') {
                // Unset local variables to free up memory
                unset(
                    $rowType,
                    $val
                );

                return null;
            }

            // Build context from merged values (includes computed collection fields)
            $baseContext = $this->contextBuilder->buildAntlersContextFromEntity($contextEntity);

            // Shallow-copy so fillMissing placeholders do not mutate the memoized bag
            $context = array_merge(
                $baseContext,
                $antlersContext
            );

            // Nested replicator / grid / group `terms` and `terms_search_index` values are
            // not covered by {@see hydrateTermsLikeFieldValuesForSchemaAntlersContext} (it
            // only walks top-level blueprint field handles). Load term models for every
            // blueprint terms-like handle present in the merged Antlers context so
            // `{{ field }}` in nested `schema_template_node` is loopable and property output
            // does not trim to empty in {@see resolveSingleReplicatorRowToValue}.
            $termsLikeBlueprintFieldsGrouped = $this->termsFields->collectTermsLikeBlueprintFieldsGroupedByHandle(
                $contextEntity
            );

            $termsLikeBlueprintFieldsGrouped = $this->templateReferences->filterGroupedTermsLikeBlueprintFieldsByAntlersTemplateReferences(
                $termsLikeBlueprintFieldsGrouped,
                $template
            );
            $termsLikePairStripHandles = array_keys(
                $termsLikeBlueprintFieldsGrouped
            );

            $context = $this->termsAugment->hydrateMergedContextTermsLikeFieldsIfRawSlugs(
                $contextEntity,
                $context,
                $termsLikeBlueprintFieldsGrouped
            );

            // Overlay keys such as replicator `activity` may hold bare term slugs;
            // when the Antlers snippet only references
            // `schema_primary_related_taxonomy_term`, blueprint-driven hydration
            // skips that handle, so resolve slug storage here before primary-term
            // injection (scoped by template references to avoid scanning every
            // overlay key on large snapshots).
            $context = $this->termsAugment->hydrateAntlersOverlayTermSlugValuesIfRaw(
                $context,
                $antlersContext,
                $template
            );

            unset(
                $termsLikeBlueprintFieldsGrouped
            );

            // Load the entries behind each `entries` field this snippet references, so
            // an `{{ field }} … {{ /field }}` pair iterates them instead of iterating
            // zero times over the query builder augmentation leaves
            $context = $this->entriesFields->hydrateReferencedEntriesFieldsForSchemaAntlersContext(
                $contextEntity,
                $context,
                $template
            );

            // Expose one taxonomy term from overlay keys so nested templates stay
            // handle-agnostic (no hardcoded replicator or taxonomy field names).
            $context = $this->primaryTerm->injectSchemaPrimaryRelatedTaxonomyTermFromAntlersOverlay(
                $context,
                $antlersContext
            );

            // Expose shared emit maps so schema_template_node aligns with graph build
            $emitWatermarkBag = $templateInstanceWatermarkBag ?? new SchemaTemplateInstanceWatermarkBag;

            $emitContext = new SchemaTemplateEmitContext(
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds,
                $graphEntryIds,
                $contextEntity,
                $emitWatermarkBag
            );
            $context[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT] = $emitContext;

            // Unset local variables to free up memory
            unset(
                $baseContext
            );

            SchemaTemplateEmitContextRuntimeStack::push($emitContext);

            try {
                // Add null placeholders for missing simple variables referenced in template
                $context = $this->templateReferences->fillMissingSimpleTemplateVariablesWithNull(
                    $template,
                    $context,
                    $termsLikePairStripHandles
                );

                $parseStart = $this->jsonLdCompositionProfiler->enabled()
                    ? microtime(true)
                    : null;

                $tplEntryId = null;
                $propKey = null;

                $tplEntryIdRaw = $context[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_ENTRY_ID] ?? null;
                $propKeyRaw = $context[SchemaOutputService::ANTLERS_SCHEMA_PROPERTY_KEY] ?? null;

                if (\is_string($tplEntryIdRaw) && $tplEntryIdRaw !== '') {
                    $tplEntryId = $tplEntryIdRaw;
                }

                if (\is_string($propKeyRaw) && $propKeyRaw !== '') {
                    $propKey = $propKeyRaw;
                }

                // Parsed directly, with no memoization. A request-scoped memo
                // wrapped this call until it was measured across four content types and
                // found to hit 3 times in 22,261 calls (0.013%). Each parse site is
                // visited once per (template, property, instance index, entity) tuple,
                // so the key could not repeat; the context-entity term that made it
                // unique is load-bearing and cannot be relaxed without serving one
                // entity's rendered property as another's.
                $parsed = Parse::template(
                    $template,
                    $context,
                    [],
                    false
                );

                if (\is_float($parseStart)) {
                    $parseMs = $this->progress->elapsedMsSince($parseStart);

                    $this->jsonLdCompositionProfiler->recordBucketSample(
                        'antlers_parse_calls',
                        'antlers_parse_ms',
                        $parseMs
                    );

                    $this->jsonLdCompositionProfiler->recordAntlersParseSample(
                        $parseMs,
                        $tplEntryId,
                        $propKey
                    );

                    unset(
                        $parseMs,
                        $parseStart
                    );
                }

                unset(
                    $propKey,
                    $propKeyRaw,
                    $tplEntryId,
                    $tplEntryIdRaw
                );
            } finally {
                SchemaTemplateEmitContextRuntimeStack::pop();
            }

            // `Parse::template()` always returns an AntlersString, so this is a plain
            // cast. It was an instanceof/is_string ladder while a memo wrapped the call
            // and could hand back `mixed`.
            $out = (string) $parsed;

            // Unset local variables to free memory
            unset(
                $context,
                $parsed,
                $rowType,
                $template,
                $termsLikePairStripHandles,
                $val
            );

            // Trim surrounding whitespace from Antlers output
            $out = trim($out);

            // Omit output that was only whitespace/newlines
            if ($out === '') {
                // Unset local variables to free memory
                unset($out);

                // Return null to omit empty Antlers output
                return null;
            }

            // ---
            // Decode JSON object/array strings so JSON-LD gets structured values
            // ---

            // $out is non-empty and already trimmed, so the first byte is safe to read
            // and the old `is_string()` / re-trim guards are gone.
            $firstByte = $out[0];

            if (
                $firstByte === '['
                || $firstByte === '{'
            ) {
                // Decode the out as JSON
                $decoded = json_decode(
                    $out,
                    true
                );

                // Check if the decoded value is an array
                if (\is_array($decoded)) {
                    // Deduplicate decoded nodes by @id when applicable
                    /** @var string|int|float|bool|array<mixed>|null $decoded */
                    $decoded = $this->jsonLdAtIdDeduplication->dedupeWithSharedEmitMapAndDecodeFirstFullRetention(
                        $decoded,
                        $emittedNodeIds
                    );

                    return $decoded;
                }
            } elseif ($firstByte === '"') {
                // ---
                // Decode JSON Text documents (valid JSON whose top-level value is a string).
                // Tags such as `schema_pronounceable_text` intentionally `json_encode` plain
                // Text so Antlers output is valid JSON; only `{` / `[` were handled above, so
                // without this pass the literal quotes survive and the graph `json_encode`
                // double-escapes (`"givenName": "\"Kaitlin\""`).
                // ---
                try {
                    // The text starts with a quote, so the decoded value is a string or a failure: the associative flag and the depth limit never apply
                    // @pest-mutate-ignore: TrueToFalse, DecrementInteger, IncrementInteger
                    $decodedScalar = json_decode(
                        $out,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );

                    if (\is_string($decodedScalar)) {
                        return $decodedScalar;
                    }
                } catch (\JsonException) {
                    // Leave Antlers output unchanged when not valid JSON Text
                }
            }

            // ---
            // Wrap @id reference strings (e.g. from get_schema_slot) as {"@id": "..."} for
            // JSON-LD
            // ---
            if ($firstByte === '#') {
                $entryId = substr($out, 1);
                if ($entryId !== '') {
                    $fullId = ($this->nodeIds)(
                        $entryId,
                        $contextEntity,
                        $graphEntryIds,
                        $visitedIds
                    );

                    return ['@id' => $fullId];
                }
            }

            return $out;
        }

        if (\is_string($rowType) && str_starts_with($rowType, 'thing_') && $val !== null && $val !== '') {
            // Only the values are read below, so the filtered ids keep their keys.
            $entryIds = \is_string($val)
                ? [$val]
                : array_filter(
                    \is_array($val) ? $val : [],
                    fn ($id): bool => \is_string($id) && $id !== ''
                );
            $resolved = [];
            foreach ($entryIds as $refId) {
                if (
                    \in_array($refId, $graphEntryIds, true)
                    || \in_array($refId, $visitedIds, true)
                    || \in_array($refId, $emittedEntryIds, true)
                ) {
                    $resolved[] = [
                        '@id' => ($this->nodeIds)(
                            $refId,
                            $contextEntity,
                            $graphEntryIds,
                            $visitedIds
                        ),
                    ];

                    continue;
                }

                $childNode = ($this->buildNode)(
                    $refId,
                    $contextEntity,
                    $graphEntryIds,
                    $visitedIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $antlersContext,
                    $templateInstanceWatermarkBag
                );
                if ($childNode !== null) {
                    // Register inline thing_* child @id for later compact-to-@id fast paths
                    $this->schemaObjectEmissionCoordinator->recordFullSchemaObjectNode(
                        $emittedNodeIds,
                        $childNode
                    );
                    // Track entry ids only when a full inline node was emitted so
                    // `{"@id":…}` placeholders do not block a later full build.
                    if (
                        isset($childNode['@type'])
                        && ! \in_array($refId, $emittedEntryIds, true)
                    ) {
                        $emittedEntryIds[] = $refId;
                    }

                    $resolved[] = $childNode;
                }
            }

            // Unset local variables to free up memory
            unset(
                $childNode,
                $entryIds,
                $refId,
                $rowType,
                $val
            );

            return $resolved !== [] ? $resolved : null;
        }

        if ($val === null || $val === '') {
            // Unset local variables to free up memory
            unset(
                $rowType,
                $val
            );

            return null;
        }

        // ---
        // Return array as-is (e.g., enumeration multi-select) so JSON-LD gets a real array
        // ---

        // Check if the value is an array and is a list
        if (
            \is_array($val)
            && array_is_list($val)
        ) {
            // Unset variables that are no longer needed
            unset(
                $rowType,
            );

            // Return the value as-is
            return $val;
        }

        $out = \is_scalar($val) ? $val : (string) json_encode($val);

        // Unset local variables to free up memory
        unset(
            $rowType,
            $val
        );

        return $out;
    }
}
