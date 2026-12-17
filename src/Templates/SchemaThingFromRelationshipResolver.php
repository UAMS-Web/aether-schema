<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use Illuminate\Support\Collection;
use Statamic\Assets\Asset;
use Statamic\Facades\Data;
use Statamic\Facades\Term;
use Statamic\Fields\Value;
use Statamic\Globals\Variables;
use Statamic\Structures\Page;
use Statamic\Taxonomies\Taxonomy;
use UAMSWeb\Aether\Schema\Templates\Relationship\RelationshipCollaborators;

/**
 * Builds JSON-LD nodes from relationship fields in direct, secondary, or
 * global traversal mode.
 *
 * When `$params['emit_context']` is a `SchemaTemplateEmitContext`, standalone
 * template builds share `emitted_node_ids` with the graph. Before expanding a
 * template, the resolver checks the target canonical `@id`: when that id
 * already has a full node in the pass map (from top-level graph slots,
 * `thing_*` resolution, or other callers that call
 * `recordFullSchemaObjectNodeEmitted`), only `{"@id":…}` is produced (no
 * subtree build). Multiple targets in one tag call reuse a per-invocation map
 * so the same canonical id is not fully built twice in the same output
 * array. Resolved nodes are not written to the shared pass map so nested
 * fragments do not pre-mark unrelated later properties; see
 * `SchemaJsonLdAtIdDeduplication` class documentation.
 *
 * The resolver itself runs the build: it reads the mode, asks the collaborators
 * of {@see RelationshipCollaborators} for the targets, expands each target's
 * template, deduplicates by canonical `@id` and caches the fragment. Each
 * collaborator has one responsibility: reading relationship values,
 * normalizing targets, collecting the targets of one traversal mode, the
 * direct mode term data filter, canonical ids, the template context and
 * template of a target, the context entity, the composition profile and the
 * subject matter keywords. The direct mode filter (`direct_term_data_equals_field`
 * and `direct_term_data_equals_value`) is described on
 * `DirectTermDataEqualsFilter`.
 */
class SchemaThingFromRelationshipResolver
{
    /** The collaborators this resolver delegates to, built on first use. */
    private ?RelationshipCollaborators $collaborators = null;

    /**
     * Create a resolver for relationship-driven schema node generation.
     *
     * @param  SchemaOutputService  $schemaOutputService  Service used to build standalone schema nodes from schema_objects templates.
     * @param  SchemaTemplatesCascadeService  $cascadeService  Service used to resolve fallback schema template ids from cascade settings.
     */
    public function __construct(
        protected SchemaOutputService $schemaOutputService,
        protected SchemaTemplatesCascadeService $cascadeService,
        protected SchemaJsonLdAtIdDeduplication $jsonLdAtIdDeduplication,
        protected ?SchemaJsonLdFragmentCache $jsonLdFragmentCache = null
    ) {}

    /**
     * Lazily resolve the cross-request fragment cache (optional constructor arg so
     * existing manual constructions keep working).
     */
    protected function fragmentCache(): SchemaJsonLdFragmentCache
    {
        // Resolve from the container on first use when not injected
        return $this->jsonLdFragmentCache ??= app(SchemaJsonLdFragmentCache::class);
    }

    /**
     * Lazily wire the collaborators around this resolver's own services.
     */
    private function parts(): RelationshipCollaborators
    {
        return $this->collaborators ??= RelationshipCollaborators::make($this->schemaOutputService, $this->cascadeService);
    }

    /**
     * Resolve keyword strings from subject_matter entries (or equivalently
     * shaped terms) reached via the same direct/secondary parameters as
     * {@see self::resolve()}.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters (`direct`, `secondary`, or `tertiary`, matching
     *                                        {@see self::resolve()}).
     * @return string JSON array of strings.
     */
    public function resolveSubjectMatterKeywords(
        array $context,
        array $params
    ): string {
        return $this->parts()->keywords->resolveSubjectMatterKeywords($context, $params);
    }

    /**
     * Resolve JSON-LD nodes from relationship fields.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters; optional `emit_context`
     *                                        `SchemaTemplateEmitContext` for shared maps
     * @return string JSON array of schema objects.
     */
    public function resolve(
        array $context,
        array $params
    ): string {
        $parts = $this->parts();

        // Only the truthiness of $profileEnabled is ever read, so the cast changes nothing.
        // @pest-mutate-ignore: RemoveBooleanCast
        $profileEnabled = (bool) config('schema_templates.json_ld_compose_profile.enabled', false);
        // The 0.0 is never read: a start time is used only when profiling is on.
        // @pest-mutate-ignore: IncrementFloat, DecrementFloat
        $resolveStart = $profileEnabled ? microtime(true) : 0.0;

        // Read the requested traversal mode
        $modeRaw = $params['mode'] ?? 'direct';

        // Normalize traversal mode to direct, secondary, or global
        $mode = \is_string($modeRaw) ? strtolower(trim($modeRaw)) : 'direct';

        // Check if the mode is not supported
        if (
            ! in_array($mode, ['secondary', 'global', 'tertiary'], true)
        ) {
            // Default to direct mode when unsupported
            $mode = 'direct';
        }

        // Read an optional explicit schema template id
        $templateIdRaw = $params['schema_object'] ?? null;

        // Normalize the explicit schema template id
        $templateId = \is_string($templateIdRaw) && $templateIdRaw !== ''
            ? $templateIdRaw
            : null;

        // Read optional shared emit maps from schema property Antlers (by reference)
        $emitContextRaw = $params['emit_context'] ?? null;
        // A value that is not an emit context is treated as none either way: the check below still reads the stack.
        // @pest-mutate-ignore: InstanceOfToTrue
        $emitContext = $emitContextRaw instanceof SchemaTemplateEmitContext
            ? $emitContextRaw
            : null;
        unset($emitContextRaw);

        if (! $emitContext instanceof SchemaTemplateEmitContext) {
            $stackEmit = SchemaTemplateEmitContextRuntimeStack::peek();

            // peek() returns an emit context or null, and $emitContext is already null here.
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($stackEmit instanceof SchemaTemplateEmitContext) {
                $emitContext = $stackEmit;
            }
        }

        // ---
        // Primary route/context entity: required before direct-mode collection; for
        // secondary, tertiary, and global modes it is resolved only when targets
        // exist so empty traversals skip Data::find / route resolution work.
        // ---
        $contextEntity = null;

        // Resolve entities from the selected traversal mode
        if ($mode === 'tertiary') {
            // Collect targets via asset (or other secondary) then term hop then field
            // The 0.0 is never read: a start time is used only when profiling is on.
            // @pest-mutate-ignore: IncrementFloat, DecrementFloat
            $collectStart = $profileEnabled ? microtime(true) : 0.0;
            $targets = $parts->tertiaryCollector->collectTargetsForTertiaryMode(
                $context,
                $params
            );
            if ($profileEnabled) {
                $parts->profiler->recordProfileCollectorSample('tertiary', $targets, $collectStart);
            }
        } elseif ($mode === 'secondary') {
            // Collect targets via one relationship hop from secondary entities
            // The 0.0 is never read: a start time is used only when profiling is on.
            // @pest-mutate-ignore: IncrementFloat, DecrementFloat
            $collectStart = $profileEnabled ? microtime(true) : 0.0;
            $targets = $parts->secondaryCollector->collectTargetsForSecondaryMode(
                $context,
                $params
            );
            if ($profileEnabled) {
                $parts->profiler->recordProfileCollectorSample('secondary', $targets, $collectStart);
            }
        } elseif ($mode === 'global') {
            // Collect targets from a global set relationship field
            // The 0.0 is never read: a start time is used only when profiling is on.
            // @pest-mutate-ignore: IncrementFloat, DecrementFloat
            $collectStart = $profileEnabled ? microtime(true) : 0.0;
            $targets = $parts->globalCollector->collectTargetsForGlobalMode($params);
            if ($profileEnabled) {
                $parts->profiler->recordProfileCollectorSample('global', $targets, $collectStart);
            }
        } else {
            // Collect targets from the current context field directly
            $contextEntity = $parts->contextEntities->resolveContextEntity($context);
            // The 0.0 is never read: a start time is used only when profiling is on.
            // @pest-mutate-ignore: IncrementFloat, DecrementFloat
            $collectStart = $profileEnabled ? microtime(true) : 0.0;
            $targets = $parts->directCollector->collectTargetsForDirectMode(
                $context,
                $params,
                $contextEntity
            );
            if ($profileEnabled) {
                $parts->profiler->recordProfileCollectorSample('direct', $targets, $collectStart);
            }
        }

        // Filter direct-mode targets to taxonomy terms matching optional data equals rule
        if ($mode === 'direct') {
            $targets = $parts->termFilter->applyDirectTermDataEqualsFilter(
                $targets,
                $params
            );
        }

        // Check whether any targets remain after collection (and direct-only filter)
        if ($targets === []) {
            unset(
                $contextEntity,
                $emitContext,
                $mode,
                $modeRaw,
                $templateId,
                $templateIdRaw
            );

            return $this->jsonEncodeNodes([]);
        }

        // Resolve context entity for template merge when collection did not need it
        if (
            in_array($mode, ['secondary', 'tertiary', 'global'], true)
        ) {
            $contextEntity = $parts->contextEntities->resolveContextEntity($context);
        }

        // Initialize the JSON-LD nodes list
        $nodes = [];

        // Track emitted @id values for deduplication
        $seenNodeIds = [];

        // Track canonical @ids that received a full node earlier in this tag call
        $builtFullCanonicalIds = [];

        // Build one JSON-LD node per resolved target entity
        foreach ($targets as $target) {
            // Normalize target payload to entity + optional template context overrides
            $resolvedTarget = $parts->targetNormalizer->normalizeResolvedTarget($target);

            // Extract entity from the normalized target payload
            $targetEntity = $resolvedTarget['entity'];

            // Extract optional template context overrides from the normalized target payload
            $targetTemplateContextOverrides = $resolvedTarget['template_context'];

            // Resolve a template id from parameter or cascade
            $resolvedTemplateId = $templateId ?? $parts->targetTemplates->resolveTemplateIdForTarget(
                $targetEntity
            );
            // Check whether no template id is available for this target (the parameter
            // and the cascade both yield only a non-empty string or null)
            if (! \is_string($resolvedTemplateId)) {
                // Skip to the next target
                continue;
            }

            // Read whether the tag should merge source_entry/source_term into the target context
            $mergeSourceContext = ! \array_key_exists('merge_source_context', $params)
                || $parts->valueReader->parseBooleanParam($params['merge_source_context']);

            // ---
            // Resolve a cross-request fragment cache key when this build is
            // page-invariant: targets sourced from a global set, no source context
            // merged in, and no row-level template context overrides.
            // ---
            $fragmentCacheKey = null;

            // Check the page-invariance conditions before consulting the cache. The
            // target must not be the route entity itself: on an entity's own page
            // its node also renders as a graph slot, and reusing a fragment built
            // elsewhere shifts template instance `@id` suffix allocation for its
            // nested credential nodes.
            if (
                ! $mergeSourceContext
                && $targetTemplateContextOverrides === []
                && (
                    $mode === 'global'
                    || (\is_string($params['global_handle'] ?? null) && trim($params['global_handle']) !== '')
                )
                && ! $parts->contextBuilder->targetEntityIsContextEntity($targetEntity, $contextEntity)
                && $this->fragmentCache()->enabled()
            ) {
                // Build the generation-scoped key for this template/target pair
                $fragmentCacheKey = $this->fragmentCache()->keyFor(
                    $resolvedTemplateId,
                    $targetEntity
                );
            }

            // ---
            // Target template context is built lazily: a fragment cache hit never
            // needs it, and `buildTemplateContextForEntity` pays a full blueprint
            // augmentation per target (~0.4s per person even when every
            // build is served from cache).
            // ---
            $targetTemplateContext = null;
            $templateContextEntity = null;

            // Build the base JSON-LD node from the schema template
            if ($emitContext instanceof SchemaTemplateEmitContext) {
                // Share emitted @id maps with the active graph for nested dedupe
                $sharedEmittedNodeIds = &$emitContext->emittedNodeIds;
                $sharedMaterializedFullNodeAtIds = &$emitContext->materializedFullNodeAtIds;

                // Resolve canonical @id for the target before any template expansion
                $preMergeCanonicalId = $parts->canonicalIds->resolveCanonicalIdForEntity(
                    $targetEntity
                );

                // Prefer a compact reference when this @id is already a full node
                $compactRef = null;
                if (
                    \is_string($preMergeCanonicalId)
                    && (
                        // An empty id compacts to nothing, and the built map below never holds an empty id (see the guard where it is filled).
                        // @pest-mutate-ignore: EmptyStringToNotEmpty
                        $preMergeCanonicalId !== ''
                    )
                ) {
                    // Check the graph pass map for a prior full emission
                    $compactRef = $this->jsonLdAtIdDeduplication
                        ->compactToReferenceIfFullNodeAlreadyEmitted(
                            $sharedEmittedNodeIds,
                            $preMergeCanonicalId
                        );

                    // Compact only when a full body for this @id survived merged output
                    if (
                        $compactRef !== null
                        && ! isset($sharedMaterializedFullNodeAtIds[$preMergeCanonicalId])
                    ) {
                        $compactRef = null;
                    }

                    // Check whether this tag call already built a full node for the id
                    if (
                        $compactRef === null
                        && isset($builtFullCanonicalIds[$preMergeCanonicalId])
                    ) {
                        // An empty ref is skipped as an empty node, and the full node with this
                        // @id is already in the output, so the reference shape changes no result.
                        // @pest-mutate-ignore: RemoveArrayItem
                        $compactRef = ['@id' => $preMergeCanonicalId];
                    }
                }

                // Skip expensive template expansion when only a reference is needed
                if ($compactRef !== null) {
                    if ($profileEnabled) {
                        $parts->profiler->recordProfileIncrement('relationship_compact_ref_hits', 1);
                    }

                    $baseNode = $compactRef;
                } else {
                    // Reuse a cross-request fragment for page-invariant builds
                    $cachedFragmentNode = $fragmentCacheKey !== null
                        ? $this->fragmentCache()->get($fragmentCacheKey)
                        : null;

                    // Reserve the fragment's template instance suffixes in this graph, so a
                    // later live build cannot reissue them, or build live when they cannot
                    // be placed
                    if (
                        $cachedFragmentNode !== null
                        && ! $this->schemaOutputService->reserveTemplateInstanceIndexesForCachedNodeFragment(
                            $cachedFragmentNode,
                            $emitContext->emittedNodeIds,
                            $emitContext->graphEntryIds,
                            $emitContext->templateInstanceWatermarkBag
                        )
                    ) {
                        $cachedFragmentNode = null;
                    }

                    // Check whether a cached fragment can stand in for the build
                    if ($cachedFragmentNode !== null) {
                        // Replay emit-map effects so later compact fast paths keep firing
                        $this->schemaOutputService->replayEmitSideEffectsFromCachedNodeFragment(
                            $cachedFragmentNode,
                            $emitContext->emittedEntryIds,
                            $sharedEmittedNodeIds,
                            $sharedMaterializedFullNodeAtIds
                        );

                        if ($profileEnabled) {
                            $parts->profiler->recordProfileIncrement('relationship_fragment_cache_hits', 1);
                        }

                        $baseNode = $cachedFragmentNode;
                    } else {
                        // Build the deferred target context now that a build is needed
                        $preparedBuildContext = $parts->contextBuilder->prepareTargetTemplateContextForBuild(
                            $targetEntity,
                            $targetTemplateContextOverrides,
                            $mergeSourceContext,
                            $contextEntity
                        );
                        $targetTemplateContext = $preparedBuildContext['context'];
                        $templateContextEntity = $preparedBuildContext['entity'];
                        unset($preparedBuildContext);

                        // Build the full template node when this @id is not yet emitted
                        // The 0.0 is never read: a start time is used only when profiling is on.
                        // @pest-mutate-ignore: IncrementFloat, DecrementFloat
                        $buildStart = $profileEnabled ? microtime(true) : 0.0;
                        $baseNode = $this->schemaOutputService
                            ->buildStandaloneSchemaObjectNodeSharingEmittedNodeIds(
                                $resolvedTemplateId,
                                $templateContextEntity,
                                $targetTemplateContext,
                                $sharedEmittedNodeIds,
                                $sharedMaterializedFullNodeAtIds,
                                $emitContext->graphEntryIds,
                                $emitContext->templateInstanceWatermarkBag
                            );
                        if ($profileEnabled) {
                            $parts->profiler->recordProfileFullBuildSample(
                                $mode,
                                $resolvedTemplateId,
                                $targetEntity,
                                $context,
                                $buildStart
                            );
                        }

                        // Store page-invariant full nodes for reuse by later composes
                        if (
                            $fragmentCacheKey !== null
                            && \is_array($baseNode)
                            && isset($baseNode['@type'])
                        ) {
                            $this->fragmentCache()->put(
                                $fragmentCacheKey,
                                $baseNode
                            );
                        }
                    }

                    unset($cachedFragmentNode);
                }

                unset(
                    $compactRef,
                    $preMergeCanonicalId
                );
            } else {
                // Reuse a cross-request fragment for page-invariant builds
                $cachedFragmentNode = $fragmentCacheKey !== null
                    ? $this->fragmentCache()->get($fragmentCacheKey)
                    : null;

                // Check whether a cached fragment can stand in for the build
                if ($cachedFragmentNode !== null) {
                    if ($profileEnabled) {
                        $parts->profiler->recordProfileIncrement('relationship_fragment_cache_hits', 1);
                    }

                    $baseNode = $cachedFragmentNode;
                } else {
                    // Build the deferred target context now that a build is needed
                    $preparedBuildContext = $parts->contextBuilder->prepareTargetTemplateContextForBuild(
                        $targetEntity,
                        $targetTemplateContextOverrides,
                        $mergeSourceContext,
                        $contextEntity
                    );
                    $targetTemplateContext = $preparedBuildContext['context'];
                    $templateContextEntity = $preparedBuildContext['entity'];
                    unset($preparedBuildContext);

                    // Use isolated emit maps when the tag runs outside graph property templates
                    // The 0.0 is never read: a start time is used only when profiling is on.
                    // @pest-mutate-ignore: IncrementFloat, DecrementFloat
                    $buildStart = $profileEnabled ? microtime(true) : 0.0;
                    $baseNode = $this->schemaOutputService->buildStandaloneSchemaObjectNode(
                        $resolvedTemplateId,
                        $templateContextEntity,
                        $targetTemplateContext
                    );
                    if ($profileEnabled) {
                        $parts->profiler->recordProfileFullBuildSample(
                            $mode,
                            $resolvedTemplateId,
                            $targetEntity,
                            $context,
                            $buildStart
                        );
                    }

                    // Store page-invariant full nodes for reuse by later composes
                    if (
                        $fragmentCacheKey !== null
                        && \is_array($baseNode)
                        && isset($baseNode['@type'])
                    ) {
                        $this->fragmentCache()->put(
                            $fragmentCacheKey,
                            $baseNode
                        );
                    }
                }

                unset($cachedFragmentNode);
            }

            // Check whether the schema template produced no node
            if ($baseNode === null) {
                // Skip to the next target
                continue;
            }

            if ($baseNode === []) {
                // Skip to the next target
                continue;
            }

            // Merge canonical target identity into the schema node (never empty: the
            // merge only sets @id on the non-empty base node)
            $node = $parts->targetTemplates->mergeTemplateNodeWithTarget(
                $baseNode,
                $targetEntity
            );

            // Read the node @id key used for deduplication
            $nodeIdKey = \is_string($node['@id'] ?? null) ? $node['@id'] : '';

            // Append the node when @id is empty or first occurrence
            if ($this->jsonLdAtIdDeduplication->shouldEmitUniqueAtIdNode(
                $nodeIdKey,
                $seenNodeIds
            )) {
                $nodes[] = $node;
            }

            // When this tag is nested in a graph build, record full nodes so later
            // relationship traversals can compact to {"@id":...} instead of rebuilding.
            if (
                $emitContext instanceof SchemaTemplateEmitContext
                && isset($node['@type'])
                && \is_string($node['@id'] ?? null)
                && $node['@id'] !== ''
            ) {
                $sharedEmittedNodeIds = &$emitContext->emittedNodeIds;
                $sharedMaterializedFullNodeAtIds = &$emitContext->materializedFullNodeAtIds;

                $this->jsonLdAtIdDeduplication->recordFullSchemaObjectNodeEmitted(
                    $sharedEmittedNodeIds,
                    $node
                );
                $sharedMaterializedFullNodeAtIds[$node['@id']] = true;

                unset(
                    $sharedEmittedNodeIds,
                    $sharedMaterializedFullNodeAtIds
                );
            }

            // Record a full inline node for subsequent targets in this invocation
            if (
                isset($node['@type'])
                && \is_string($node['@id'] ?? null)
                && (
                    // Only non-empty ids are ever looked up in this map (see the pre-merge check), so an empty key is never read.
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    $node['@id'] !== ''
                )
            ) {
                // Track full nodes built in this tag invocation only (shared map
                // is not updated here so nested fragments do not pre-mark @id as
                // emitted for unrelated later properties; see
                // SchemaJsonLdAtIdDeduplication class doc).
                // The map is read only with isset(), which is true for a stored false too.
                // @pest-mutate-ignore: TrueToFalse
                $builtFullCanonicalIds[$node['@id']] = true;
            }

            // Unset local variables to free memory
            unset(
                $baseNode,
                $node,
                $nodeIdKey,
                $resolvedTemplateId,
                $resolvedTarget,
                $target,
                $targetEntity,
                $targetTemplateContext,
                $targetTemplateContextOverrides,
                $templateContextEntity,
                $fragmentCacheKey,
                $mergeSourceContext
            );

            // Freeing only: both names are bound by reference again before any later use.
            // @pest-mutate-ignore: IfNegated, InstanceOfToTrue, InstanceOfToFalse
            if ($emitContext instanceof SchemaTemplateEmitContext) {
                unset(
                    $sharedEmittedNodeIds,
                    $sharedMaterializedFullNodeAtIds
                );
            }
        }

        // Unset local variables to free memory
        unset(
            $contextEntity,
            $emitContext,
            $mode,
            $modeRaw,
            $seenNodeIds,
            $builtFullCanonicalIds,
            $targets,
            $templateId,
            $templateIdRaw
        );

        // Encode nodes as JSON output
        if ($profileEnabled) {
            // A scale of 999 or 1001 is not distinguishable from 1000 in an elapsed time.
            // @pest-mutate-ignore: IncrementInteger, DecrementInteger
            $elapsedMs = (microtime(true) - $resolveStart) * 1000;
            $parts->profiler->recordProfileIncrement('relationship_resolve_calls', 1);
            $parts->profiler->recordProfileAddMs('relationship_resolve_ms', $elapsedMs);
        }

        return $this->jsonEncodeNodes($nodes);
    }

    /**
     * Encode nodes as JSON output.
     *
     * @param  array<int, array<string, mixed>>  $nodes  Node list.
     * @return string JSON output.
     */
    private function jsonEncodeNodes(
        array $nodes
    ): string {
        // Encode with unescaped slashes and unicode
        $json = json_encode($nodes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Return fallback empty array on encoding failure
        return $json !== false ? $json : '[]';
    }
}
