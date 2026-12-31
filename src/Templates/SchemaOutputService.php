<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Fluent;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Data;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Parse;
use Statamic\Facades\URL;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Value;
use Statamic\Statamic;
use Statamic\Structures\Page;
use Statamic\Taxonomies\LocalizedTerm;
use UAMSWeb\Aether\Schema\Support\AudioSeries;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;

/**
 * Produces the final schema script tag (or empty string) for the current
 * request using the Schema Templates cascade.
 *
 * Four slots (subject, website, webpage, main content) are each filled by
 * a schema_objects entry id resolved from cascade or tag parameters. Each
 * selected entry's schema (type + properties) is output as a JSON-LD node.
 */
class SchemaOutputService
{
    private ?SchemaOutputCollaborators $collaborators = null;

    /**
     * Antlers context key: non-negative int suffixes schema_objects @id fragments
     * as {entryId}-0, {entryId}-1 when the same template is emitted repeatedly.
     */
    public const string ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX = 'schema_template_instance_index';

    /**
     * Antlers context key: optional list of Schema.org type name strings for
     * {@see SchemaTemplateNode} `type_override` (validated in
     * {@see self::schemaObjectEntryToNode()}).
     *
     * @see self::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX
     */
    public const string ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE = 'schema_template_type_override';

    /**
     * Antlers context key: {@see SchemaTemplateEmitContext} for shared emit maps
     * during property template parsing (used by `schema_template_node`).
     */
    public const string ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT = 'schema_template_emit_context';

    /**
     * Antlers context key: schema_objects template entry id currently being built.
     *
     * Used for profiling and context-aware memo keys.
     */
    public const string ANTLERS_SCHEMA_TEMPLATE_ENTRY_ID = 'schema_template_entry_id';

    /**
     * Antlers context key: schema property key currently being resolved.
     *
     * Used for profiling and context-aware memo keys.
     */
    public const string ANTLERS_SCHEMA_PROPERTY_KEY = 'schema_template_property_key';

    /**
     * Antlers context key: effective committed instance index for the current schema
     * template.
     *
     * Used for memoizing repeated Antlers parses within one compose.
     */
    public const string ANTLERS_SCHEMA_TEMPLATE_EFFECTIVE_INSTANCE_INDEX = 'schema_template_effective_instance_index';

    /**
     * Antlers context key: primary taxonomy term resolved from the live overlay
     * (`schema_template_node` snapshot) for nested property templates.
     *
     * When the overlay introduces one or more hydrated terms-like values, the
     * first key in lexicographic order whose merged value is a non-empty term
     * collection or a single term wins; its first term is exposed as a
     * {@see Fluent} flattening of that term for dot access / loops (production), or a
     * {@see LocalizedTerm} in tests when Mockery supplies a double.
     */
    public const string ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM = 'schema_primary_related_taxonomy_term';

    /**
     * Antlers context key: whether an audio entry's selected `series`
     * (`audio_series`) term declares the `podcast` subtype, so the shared audio
     * schema templates gate podcast-only properties (`audio`, `episodeNumber`,
     * `associatedMedia`, `partOfSeason`, `partOfSeries`) on
     * `{{ if is_podcast_episode }}`. Computed in PHP via `Term::find`, so
     * it holds under the schema subsystem's synthetic in-memory fixtures where
     * terms-field augmentation does not hydrate.
     */
    public const string ANTLERS_IS_PODCAST_EPISODE = 'is_podcast_episode';

    /**
     * Overlay keys the schema runtime sets for itself. They are never a terms
     * field to hydrate or a taxonomy selection to resolve.
     *
     * @var list<string>
     */
    public const array RESERVED_ANTLERS_OVERLAY_KEYS = [
        self::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX,
        self::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE,
        self::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT,
        self::ANTLERS_SCHEMA_TEMPLATE_ENTRY_ID,
        self::ANTLERS_SCHEMA_PROPERTY_KEY,
        self::ANTLERS_SCHEMA_PRIMARY_RELATED_TAXONOMY_TERM,
    ];

    public const string REBUILD_CHECKPOINT_ATTRIBUTE = '_app_schema_rebuild_checkpoint';

    public function __construct(
        protected SchemaTemplatesCascadeService $cascadeService,
        protected SchemaClassificationsIdentifiersMerger $schemaClassificationsIdentifiersMerger,
        protected SchemaJsonLdAtIdDeduplication $jsonLdAtIdDeduplication,
        protected SchemaJsonLdSchemaObjectEmissionCoordinator $schemaObjectEmissionCoordinator,
        protected JsonLdCompositionProfiler $jsonLdCompositionProfiler,
        protected MedicalOrganizationSubtypeAtTypeResolver $medicalOrganizationSubtypeAtTypeResolver,
        protected PodcastEpisodeAtTypeResolver $podcastEpisodeAtTypeResolver
    ) {}

    /**
     * The collaborators the service delegates to, built on first use.
     */
    private function parts(): SchemaOutputCollaborators
    {
        return $this->collaborators ??= SchemaOutputCollaborators::make(
            $this->jsonLdAtIdDeduplication,
            $this->schemaObjectEmissionCoordinator,
            $this->jsonLdCompositionProfiler,
            $this->schemaObjectEntryToNode(...),
            $this->entryIdToNodeId(...),
        );
    }

    /**
     * Resolve identifiers/classifications tab Antlers replicator rows to strings for
     * mergers.
     *
     * Delegates to {@see resolveSingleReplicatorRowToValue()} with empty graph scope.
     * Non-string resolved values become JSON strings so
     * {@see SchemaIdentifierMergerInterface} receives a scalar string for merger
     * {@see Mergers\SchemaIdentifierMergerInterface::buildFragment()}.
     *
     * @param  array<string, mixed>  $row  Replicator row (keys: type, value, enabled)
     */
    public function resolveIdentifiersTabAntlersRow(
        array $row,
        EntryContract|Term|null $contextEntity
    ): ?string {
        if (($row['type'] ?? null) !== 'antlers') {
            return null;
        }

        $emittedEntryIds = [];
        $emittedNodeIds = [];
        $materializedFullNodeAtIds = [];

        $resolved = $this->parts()->propertyValues->resolveSingleReplicatorRowToValue(
            $row,
            $contextEntity,
            [],
            [],
            $emittedEntryIds,
            $emittedNodeIds,
            $materializedFullNodeAtIds,
            []
        );

        if ($resolved === null) {
            return null;
        }

        if (\is_string($resolved)) {
            $trimmed = trim($resolved);

            return $trimmed === '' ? null : $trimmed;
        }

        if (\is_int($resolved) || \is_float($resolved) || \is_bool($resolved)) {
            return (string) $resolved;
        }

        try {
            $encoded = json_encode(
                $resolved,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } catch (\JsonException) {
            return null;
        }

        return $encoded;
    }

    /**
     * Output script tag with JSON-LD for the current entry/term, or empty string.
     *
     * Tag parameters (subject, website, webpage, main_content) override the
     * cascade for each slot with an entry id. When omitted, cascade values are used.
     *
     * `page_url` is the address of a page that shows the entry somewhere other than at
     * its own URL, and replaces `{{ permalink }}` in the slots. `main_content_type`
     * names the types of the main content node, separated by `|`.
     *
     * @param  array{subject?: string, website?: string, webpage?: string, main_content?: string, page_url?: string, main_content_type?: string}  $tagParams  Entry id overrides per slot, and what the page says about itself
     */
    public function outputForCurrentContext(array $tagParams = []): string
    {
        if (Statamic::isCpRoute()) {
            return '';
        }

        $entity = $this->resolveEntity();

        if ($entity === null) {
            return '';
        }

        $resolved = $this->cascadeService->resolve($entity);

        if (! $resolved['enabled']) {
            // Unset local variables to free up memory
            unset(
                $resolved
            );

            return '';
        }

        $subjectEntryId = $this->normalizeEntryId($tagParams['subject'] ?? $resolved['subject_entry']);
        $websiteEntryId = $this->normalizeEntryId($tagParams['website'] ?? $resolved['website_entry']);
        $webpageEntryId = $this->normalizeEntryId($tagParams['webpage'] ?? $resolved['webpage_entry']);
        $mainContentEntryId = $this->normalizeEntryId(
            $tagParams['main_content'] ?? $resolved['main_content_entry']
        );

        // Unset local variables to free up memory
        unset(
            $resolved
        );

        if (
            $subjectEntryId === null
            && $websiteEntryId === null
            && $webpageEntryId === null
            && $mainContentEntryId === null
        ) {
            // Unset local variables to free up memory
            unset(
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId
            );

            return '';
        }

        // Collect what the page says about itself, for the nodes of its slots
        $pageContext = $this->pageAntlersContext($tagParams['page_url'] ?? '');
        $mainContentContext = $pageContext;
        if (isset($tagParams['main_content_type'])) {
            $mainContentContext[self::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE] = explode('|', $tagParams['main_content_type']);
        }

        // Read the cache enabled configuration: the master switch and the
        // output-cache switch must both be on.
        $cacheEnabled = config(
            'schema_templates.json_ld_cache.enabled',
            true
        ) && config(
            'schema_templates.json_ld_cache.output_enabled',
            true
        );

        // Read the cache TTL configuration
        $cacheTtlSecondsConfig = config(
            'schema_templates.json_ld_cache.ttl_seconds',
            3600
        );
        // A non-numeric TTL reads as 0 or -1, and any value at or below 0 composes uncached
        // @pest-mutate-ignore: DecrementInteger
        $cacheTtlSeconds = is_numeric($cacheTtlSecondsConfig) ? (int) $cacheTtlSecondsConfig : 0;

        // Check if the cache is enabled and the TTL is greater than 0. A TTL of 0
        // that reached the cache would store nothing, so each call would compose
        // either way.
        if (
            ! $cacheEnabled
            || $cacheTtlSeconds <= 0
        ) {
            // Build the JSON-LD script tag for resolved slots
            $uncached = $this->composeJsonLdOutputScriptTagForResolvedSlots(
                $entity,
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId,
                null,
                $pageContext,
                $mainContentContext
            );

            // Unset local variables to free up memory
            unset(
                $cacheEnabled,
                $cacheTtlSeconds,
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId,
                $entity
            );

            // Return the JSON-LD script tag
            return $uncached;
        }

        // Resolve the JSON-LD cache
        $jsonLdCache = app(SchemaJsonLdOutputCache::class);

        // Build the cache key. Null means the context entity carries no
        // persisted id, so no key can distinguish it from another such entity.
        // Compose uncached rather than risk serving one entity's
        // JSON-LD as another's.
        $cacheKey = $jsonLdCache->cacheKey(
            $entity,
            $tagParams,
            $subjectEntryId,
            $websiteEntryId,
            $webpageEntryId,
            $mainContentEntryId
        );

        if ($cacheKey === null) {
            $composed = $this->composeJsonLdOutputScriptTagForResolvedSlots(
                $entity,
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId,
                null,
                $pageContext,
                $mainContentContext
            );

            // Unset local variables to free up memory
            unset(
                $cacheEnabled,
                $cacheTtlSeconds,
                $jsonLdCache,
                $cacheKey,
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId,
                $entity
            );

            return $composed;
        }

        // Serve the JSON-LD script tag from the cache. After expiry or a bust the
        // previous payload is served and the rebuild runs after the response,
        // so a reader never waits while a previous payload exists.
        $cached = $jsonLdCache->remember(
            $cacheKey,
            $cacheTtlSeconds,
            fn (?Closure $checkpoint): string => $this->composeJsonLdOutputScriptTagForResolvedSlots(
                $entity,
                $subjectEntryId,
                $websiteEntryId,
                $webpageEntryId,
                $mainContentEntryId,
                $checkpoint,
                $pageContext,
                $mainContentContext
            )
        );

        // Unset local variables to free up memory
        unset(
            $cacheEnabled,
            $cacheTtlSeconds,
            $jsonLdCache,
            $cacheKey,
            $subjectEntryId,
            $websiteEntryId,
            $webpageEntryId,
            $mainContentEntryId,
            $entity
        );

        // Return the cached JSON-LD script tag
        return $cached;
    }

    /**
     * Build the Antlers values that give a page's own address to its schema templates.
     *
     * @param  string  $pageUrl  Address of the page, or an empty string for the entry's own
     * @return array<string, string>
     */
    private function pageAntlersContext(string $pageUrl): array
    {
        $pageUrl = trim($pageUrl);

        return $pageUrl === '' ? [] : ['permalink' => $pageUrl];
    }

    /**
     * Encode a JSON-LD graph or node for embedding in a `<script
     * type="application/ld+json">` element.
     *
     * `JSON_HEX_TAG` escapes `<` and `>` (to `<` / `>`) so an
     * editor-controlled property value containing a literal `</script>` cannot
     * terminate the script element and inject markup into the page. The result
     * is still valid JSON-LD that structured-data consumers parse identically.
     * `JSON_UNESCAPED_SLASHES`/`JSON_UNESCAPED_UNICODE` are preserved for output
     * size and readability; neither is a safety mechanism in a script context.
     *
     * @param  mixed  $data  The graph array or single node to serialize.
     * @return string|false The encoded JSON, or false on failure.
     */
    private function encodeJsonLdForScript(mixed $data): string|false
    {
        return json_encode(
            $data,
            JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Build the JSON-LD script tag for resolved graph slot entry ids (uncached body).
     *
     * @param  string|null  $subjectEntryId  Normalized subject schema_objects id
     * @param  string|null  $websiteEntryId  Normalized website schema_objects id
     * @param  string|null  $webpageEntryId  Normalized webpage schema_objects id
     * @param  string|null  $mainContentEntryId  Normalized main content schema_objects id
     * @param  (Closure(): void)|null  $checkpoint  Detects a newer publish during a deferred rebuild
     * @param  array<string, mixed>  $pageContext  Antlers values for the subject, website and webpage nodes
     * @param  array<string, mixed>  $mainContentContext  Antlers values for the main content node
     */
    protected function composeJsonLdOutputScriptTagForResolvedSlots(
        EntryContract|Term $entity,
        ?string $subjectEntryId,
        ?string $websiteEntryId,
        ?string $webpageEntryId,
        ?string $mainContentEntryId,
        ?Closure $checkpoint = null,
        array $pageContext = [],
        array $mainContentContext = []
    ): string {
        $composeWallStart = microtime(true);

        $this->jsonLdCompositionProfiler->reset();
        $fieldCacheRequest = SchemaFieldRepository::beginRender();
        $renderMemoRequest = RenderScopedMemo::begin();
        $checkpointRequest = $checkpoint instanceof Closure && app()->bound('request') ? request() : null;
        $previousCheckpoint = $checkpointRequest?->attributes->get(self::REBUILD_CHECKPOINT_ATTRIBUTE);
        $checkpointRequest?->attributes->set(self::REBUILD_CHECKPOINT_ATTRIBUTE, $checkpoint);

        try {
            $graph = [];
            $graphEntryIds = array_values(
                array_filter(
                    [
                        $subjectEntryId,
                        $websiteEntryId,
                        $webpageEntryId,
                        $mainContentEntryId,
                    ],
                    fn (?string $id): bool => $id !== null && $id !== ''
                )
            );
            // Track entry ids for which a full node is already emitted (top-level or nested)
            $emittedEntryIds = $graphEntryIds;

            // ---
            // Track emitted node @id values so repeated full objects become @id references
            // ---

            // Initialize the emitted node ids array
            $emittedNodeIds = [];

            // Track @id keys whose full JSON-LD object survived shared dedupe (compact gate)
            $materializedFullNodeAtIds = [];

            // Distinct template instance @id suffixes when explicit instance_index repeats
            // under the same scope entity (e.g. multiple contacts under one org context).
            $templateInstanceWatermarkBag = new SchemaTemplateInstanceWatermarkBag;

            // Loop through the slot entry ids
            foreach (
                [
                    'subject' => $subjectEntryId,
                    'website' => $websiteEntryId,
                    'webpage' => $webpageEntryId,
                    'main_content' => $mainContentEntryId,
                ] as $slot => $entryId
            ) {
                if ($entryId === null) {
                    continue;
                }

                $this->parts()->progress->checkRebuildGeneration();
                $nodeBuildStart = $this->jsonLdCompositionProfiler->enabled()
                    ? microtime(true)
                    : null;

                $node = $this->schemaObjectEntryToNode(
                    $entryId,
                    $entity,
                    $graphEntryIds,
                    [],
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $slot === 'main_content' ? $mainContentContext : $pageContext,
                    $templateInstanceWatermarkBag,
                    $mainContentEntryId
                );

                if (\is_float($nodeBuildStart)) {
                    $this->jsonLdCompositionProfiler->recordBucketSample(
                        'schema_object_node_build_calls',
                        'schema_object_node_build_ms',
                        $this->parts()->progress->elapsedMsSince($nodeBuildStart)
                    );

                    unset($nodeBuildStart);
                }

                if ($node !== null && $node !== []) {
                    // Register top-level graph @id so property tags can compact without expanding
                    $this->schemaObjectEmissionCoordinator->recordFullSchemaObjectNode(
                        $emittedNodeIds,
                        $node
                    );
                    $graph[] = $node;

                    // Drop speculative materialized keys so later slots / nested tags only
                    // compact when a full body exists under committed graph trees.
                    $this->jsonLdAtIdDeduplication->syncMaterializedFullNodeAtIdsToUnionOfTreeRoots(
                        $graph,
                        $materializedFullNodeAtIds
                    );
                }

                // Unset local variables to free up memory
                unset(
                    $node
                );
            }

            if ($graph === []) {
                // Unset local variables to free up memory
                unset(
                    $graph,
                    $graphEntryIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $templateInstanceWatermarkBag
                );

                return '';
            }

            // Collapse repeated full nodes that share a canonical `@id` to compact
            // references after all graph slots are built (nested branches may inline
            // the same `Credential` or other entity more than once).
            $dedupeStart = $this->jsonLdCompositionProfiler->enabled()
                ? microtime(true)
                : null;

            /** @var array<int, mixed> $graph */
            $graph = $this->jsonLdAtIdDeduplication->dedupeWithFreshEmitMap(
                $graph
            );

            if (\is_float($dedupeStart)) {
                $this->jsonLdCompositionProfiler->recordBucketSample(
                    'dedupe_calls',
                    'dedupe_ms',
                    $this->parts()->progress->elapsedMsSince($dedupeStart)
                );

                unset($dedupeStart);
            }

            $this->jsonLdAtIdDeduplication->syncMaterializedFullNodeAtIdsToUnionOfTreeRoots(
                $graph,
                $materializedFullNodeAtIds
            );

            // Re-expand bare {"@id":…} leaves when no matching full node exists anywhere
            // in the graph (type/property agnostic repair after dedupe / compact paths).
            $inflateStart = $this->jsonLdCompositionProfiler->enabled()
                ? microtime(true)
                : null;

            $this->parts()->inflater->inflateBareAtIdReferencesMissingFullNodesInGraph(
                $graph,
                $entity,
                $graphEntryIds,
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds,
                $templateInstanceWatermarkBag
            );

            if (\is_float($inflateStart)) {
                $this->jsonLdCompositionProfiler->recordBucketSample(
                    'inflate_calls',
                    'inflate_ms',
                    $this->parts()->progress->elapsedMsSince($inflateStart)
                );

                unset($inflateStart);
            }

            $dedupeStart = $this->jsonLdCompositionProfiler->enabled()
                ? microtime(true)
                : null;

            /** @var array<int, mixed> $graph */
            $graph = $this->jsonLdAtIdDeduplication->dedupeWithFreshEmitMap(
                $graph
            );

            if (\is_float($dedupeStart)) {
                $this->jsonLdCompositionProfiler->recordBucketSample(
                    'dedupe_calls',
                    'dedupe_ms',
                    $this->parts()->progress->elapsedMsSince($dedupeStart)
                );

                unset($dedupeStart);
            }

            $output = [
                '@context' => 'https://schema.org',
                '@graph' => $graph,
            ];

            // Serialize to JSON for Antlers output
            $jsonEncodeStart = $this->jsonLdCompositionProfiler->enabled()
                ? microtime(true)
                : null;

            $json = $this->encodeJsonLdForScript($output);

            if (\is_float($jsonEncodeStart)) {
                $this->jsonLdCompositionProfiler->recordBucketSample(
                    'json_encode_calls',
                    'json_encode_ms',
                    $this->parts()->progress->elapsedMsSince($jsonEncodeStart)
                );

                unset($jsonEncodeStart);
            }

            // Build the script tag
            $script = '<script type="application/ld+json">'."\n".$json."\n".'</script>';

            // Unset local variables to free up memory
            unset(
                $graph,
                $graphEntryIds,
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds,
                $templateInstanceWatermarkBag,
                $output,
                $json
            );

            // Return the script tag
            return $script;
        } finally {
            if ($checkpointRequest !== null) {
                if ($previousCheckpoint instanceof Closure) {
                    $checkpointRequest->attributes->set(self::REBUILD_CHECKPOINT_ATTRIBUTE, $previousCheckpoint);
                } else {
                    $checkpointRequest->attributes->remove(self::REBUILD_CHECKPOINT_ATTRIBUTE);
                }
            }
            SchemaFieldRepository::endRender($fieldCacheRequest);
            RenderScopedMemo::end($renderMemoRequest);
            $this->jsonLdCompositionProfiler->finalize(
                $this->parts()->progress->elapsedMsSince($composeWallStart)
            );
        }
    }

    /**
     * Normalize tag or cascade value to single entry id or null.
     *
     * @param  mixed  $value  Entry id (string) or array of one id
     */
    protected function normalizeEntryId(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (\is_array($value)) {
            $first = reset($value);

            // A null first item is neither scalar nor Stringable
            return ! in_array($first, [false, ''], true) && (\is_scalar($first) || $first instanceof \Stringable) ? (string) $first : null;
        }

        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : null;
    }

    /**
     * Resolve a `@type` override for the location's own node from the context
     * entity's editor-selected `schema_medicalorganization_subtype`.
     *
     * Returns the resolved multi-type list (e.g. `[DiagnosticLab, LocalBusiness]`)
     * only when the context entity carries a non-empty MedicalOrganization
     * subtype that refines the schema entry's declared type(s); otherwise null,
     * so the declared `@type` stands. The refinement check scopes the rule to
     * the location's MedicalOrganization node and leaves nested ContactPoint /
     * PostalAddress nodes (which share the same context entity) untouched.
     *
     * @param  list<string>  $entryTypeNames  The schema entry's declared types
     * @return list<string>|null Override `@type` list, or null to keep declared
     */
    public function resolveContextEntitySubtypeAtType(
        EntryContract|Term|null $contextEntity,
        array $entryTypeNames
    ): ?array {
        if (! $contextEntity instanceof EntryModel || $entryTypeNames === []) {
            return null;
        }

        $rawSubtype = $contextEntity->get('schema_medicalorganization_subtype');
        if ($rawSubtype instanceof Value) {
            $rawSubtype = $rawSubtype->value();
        }

        if (! \is_string($rawSubtype)) {
            return null;
        }

        // An empty subtype resolves to no @type below
        $subtype = trim($rawSubtype);

        $atType = $this->medicalOrganizationSubtypeAtTypeResolver->resolve($subtype);
        if ($atType === []) {
            return null;
        }

        // Only override when the chosen subtype refines a declared entry type
        // (e.g. DiagnosticLab refines MedicalOrganization); this keeps the rule
        // scoped to the location's own business node.
        if (! $this->parts()->effectiveSchema->typeOverrideListIsCompatibleWithEntryTypes([$subtype], $entryTypeNames)) {
            return null;
        }

        // Unset local variables to free up memory
        unset($rawSubtype);

        return $atType;
    }

    /**
     * Resolve a `@type` co-type for an audio content node when its series is a
     * podcast.
     *
     * Returns the declared types with `PodcastEpisode` appended only when the
     * context entity's selected `series` (`audio_series`) term declares the
     * `podcast` subtype and the declared type is a `CreativeWork` the co-type
     * refines; otherwise null, so a non-podcast recording keeps its declared
     * `Article` type. The `series` field is shared with the video collections
     * (→ `video_series`), so {@see AudioSeries::entrySeriesHasSubtype} scopes the
     * check to entries whose `series` targets `audio_series`; the caller also
     * gates it to the entity's own business node.
     *
     * @param  list<string>  $entryTypeNames  The node's declared types
     * @return list<string>|null Co-typed `@type` list, or null to keep declared
     */
    public function resolvePodcastEpisodeAtType(
        EntryContract|Term|null $contextEntity,
        array $entryTypeNames
    ): ?array {
        if (! $contextEntity instanceof EntryModel || $entryTypeNames === []) {
            return null;
        }

        if (! AudioSeries::entrySeriesHasSubtype($contextEntity, AudioSeries::SUBTYPE_PODCAST)) {
            return null;
        }

        $atType = $this->podcastEpisodeAtTypeResolver->resolve($entryTypeNames);
        if ($atType === []) {
            return null;
        }

        return $atType;
    }

    /**
     * Reserve the template instance indexes a cached node fragment carries in
     * this graph build, or refuse the fragment.
     *
     * A fragment keeps the instance-suffixed `@id`s (`<template uuid>-<index>`)
     * the build that cached it allocated. Replaying it marks those ids emitted,
     * so unless the watermark bag also moves past them, a later live build under
     * the same template allocates the same suffixes, finds them already emitted,
     * and compacts its own nodes to references to the fragment's: a person's
     * page then points `hasOccupation` at another person's occupations.
     * Each suffixed full node in the fragment
     * therefore raises the watermark for its template under this graph's
     * allocation anchor.
     *
     * The fragment is refused, so the caller builds the node live, when its ids
     * cannot be placed in this graph: a suffixed full node whose `@id` this
     * graph already emitted (a different node under the same id), a reference
     * to a suffixed `@id` the fragment does not define (it named a node of the
     * build that cached it), or a graph with no allocation anchor to reserve
     * under. Nothing is reserved when the fragment is refused.
     *
     * @param  array<string, mixed>  $fragment  Cached node fragment
     * @param  array<string, bool>  $emittedNodeIds  Node @id values this graph has emitted
     * @param  array<int, string>  $graphEntryIds  Graph slot entry ids (anchor = first non-empty)
     * @param  SchemaTemplateInstanceWatermarkBag  $watermarkBag  This graph's instance suffix allocator
     * @return bool True when the fragment can be used, its indexes now reserved
     */
    public function reserveTemplateInstanceIndexesForCachedNodeFragment(
        array $fragment,
        array $emittedNodeIds,
        array $graphEntryIds,
        SchemaTemplateInstanceWatermarkBag $watermarkBag
    ): bool {
        return $this->parts()->watermarks->reserveTemplateInstanceIndexesForCachedNodeFragment($fragment, $emittedNodeIds, $graphEntryIds, $watermarkBag);
    }

    /**
     * Replay the emit-map side effects of a cached standalone node fragment.
     *
     * A live build records every nested full node on the shared emit maps as it
     * goes; a memo or fragment-cache hit must leave those maps in an equivalent
     * state so later compact fast paths keep firing. Every full object (`@id` +
     * `@type`) in the fragment is recorded as emitted and materialized, and
     * schema_objects entry uuids recovered from `@id` fragments are appended to
     * the emitted entry list.
     *
     * @param  mixed  $fragment  Cached node fragment (array tree)
     * @param  array<int, string>  $emittedEntryIds  Shared emitted entry ids (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Shared emitted node map (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Shared materialized map (by reference)
     */
    public function replayEmitSideEffectsFromCachedNodeFragment(
        mixed $fragment,
        array &$emittedEntryIds,
        array &$emittedNodeIds,
        array &$materializedFullNodeAtIds
    ): void {
        $this->parts()->watermarks->replayEmitSideEffectsFromCachedNodeFragment($fragment, $emittedEntryIds, $emittedNodeIds, $materializedFullNodeAtIds);
    }

    /**
     * Build a JSON-LD node from a schema_objects entry's front matter.
     *
     * Uses raw schema (type + properties). @id is "#" + entry id. @type is
     * schema.type (string if one, array if multiple). Properties are resolved
     * from schema.properties; empty/null values are omitted. When a property
     * uses the Antlers replicator set, its template is parsed with the
     * context entity. When a property uses the Thing set (entries), referenced
     * entries are output as @id reference if already in the graph or inline node.
     *
     * @param  string  $entryId  Entry id (from schema_objects collection)
     * @param  EntryContract|Term|null  $contextEntity  Current entry/term for Antlers context
     * @param  array<int, string>  $graphEntryIds  Entry ids already in the graph (use @id for these)
     * @param  array<int, string>  $visitedIds  Entry ids being built (avoid cycles)
     * @param  array<int, string>  $emittedEntryIds  Entry ids for which a full node was already output (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Node @id values already emitted (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @param  SchemaTemplateInstanceWatermarkBag|null  $templateInstanceWatermarkBag  Per-build instance suffix allocator
     * @param  string|null  $contextOwnBusinessNodeEntryId  The context entity's own business node id (its resolved main_content slot); the subtype-derived `@type` applies only to this node, never to shared graph slots
     * @return array<string, mixed>|null Node with @id, @type and properties, or null if entry/schema missing
     */
    protected function schemaObjectEntryToNode(
        string $entryId,
        EntryContract|Term|null $contextEntity = null,
        array $graphEntryIds = [],
        array $visitedIds = [],
        array &$emittedEntryIds = [],
        array &$emittedNodeIds = [],
        array &$materializedFullNodeAtIds = [],
        array $antlersContext = [],
        ?SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag = null,
        ?string $contextOwnBusinessNodeEntryId = null
    ): ?array {
        if (\in_array($entryId, $visitedIds, true)) {
            return null;
        }

        $entry = EntryFacade::find($entryId);

        if (! $entry instanceof EntryModel) {
            return null;
        }

        $effectiveSchema = $this->parts()->effectiveSchema->getEffectiveSchema($entry, $visitedIds);

        if ($effectiveSchema === null) {
            return null;
        }

        $type = $effectiveSchema['type'];
        $properties = $effectiveSchema['properties'];

        $typeArray = \is_array($type)
            ? array_values(array_filter($type, fn ($t): bool => $t !== null && $t !== ''))
            : ($type !== null && $type !== '' ? [$type] : []);

        if ($typeArray === []) {
            return null;
        }

        $entryTypeNames = $this->parts()->effectiveSchema->normalizeEffectiveSchemaTypeToStringList($type);
        $typeOverrideList = $this->parts()->effectiveSchema->normalizeTypeOverrideContextList(
            $antlersContext[self::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE] ?? null
        );
        $typeForAtType = $typeArray;
        $subtypeAtType = null;
        $podcastAtType = null;
        // The compatibility check is false when either list is empty
        if ($this->parts()->effectiveSchema->typeOverrideListIsCompatibleWithEntryTypes($typeOverrideList, $entryTypeNames)) {
            $typeForAtType = $typeOverrideList;
        } elseif (
            $contextOwnBusinessNodeEntryId !== null
            && $entryId === $contextOwnBusinessNodeEntryId
        ) {
            // No explicit Antlers `type_override`: derive `@type` from the
            // context entity's MedicalOrganization subtype when it refines the
            // declared type. Drives the location's own business node to its
            // selected subtype and the DiagnosticLab multi-type.
            //
            // Scope strictly to the context entity's OWN business node, its
            // resolved main_content slot, passed in explicitly. This is NOT any
            // id in $graphEntryIds: a location page also carries the shared
            // site-default subject_entry (the site's MedicalOrganization) as a
            // graph slot built under this same context entity, and it, like a
            // nested thing_* ref (e.g. parentOrganization → that same node)
            // must keep its own declared @type, never the location's subtype.
            $subtypeAtType = $this->resolveContextEntitySubtypeAtType($contextEntity, $entryTypeNames);
            if ($subtypeAtType !== null) {
                $typeForAtType = $subtypeAtType;
            } else {
                // Otherwise co-type the audio content node as a PodcastEpisode
                // when the context entity's series is a podcast subtype. Same own-business-node scoping as the subtype rule: a
                // non-podcast recording keeps its declared Article type, and a
                // nested / shared node (built for a different context) is never
                // relabeled.
                $podcastAtType = $this->resolvePodcastEpisodeAtType($contextEntity, $entryTypeNames);
                if ($podcastAtType !== null) {
                    $typeForAtType = $podcastAtType;
                }
            }
        }

        unset(
            $entryTypeNames,
            $typeOverrideList,
            $subtypeAtType,
            $podcastAtType
        );

        $visited = array_merge($visitedIds, [$entryId]);

        // Optional instance index for unique @id when reusing a template entry;
        // when a watermark bag is present, bump past prior emissions for this
        // template id under the same scope entity (see resolveEffective…).
        $templateInstanceIndex = $this->parts()->watermarks->resolveEffectiveTemplateInstanceIndexForWatermark(
            $entryId,
            $contextEntity,
            $graphEntryIds,
            $antlersContext,
            $templateInstanceWatermarkBag,
            true
        );

        // ---
        // Drop reserved key so nested schema and Antlers templates do not see it
        // ---

        // Initialize the antlers context for properties
        $antlersContextForProperties = $antlersContext;

        // Unset the reserved key so nested schema and Antlers templates do not see it
        unset(
            $antlersContextForProperties[self::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX],
            $antlersContextForProperties[self::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE]
        );

        $antlersContextForProperties[self::ANTLERS_SCHEMA_TEMPLATE_ENTRY_ID] = $entryId;
        $antlersContextForProperties[self::ANTLERS_SCHEMA_TEMPLATE_EFFECTIVE_INSTANCE_INDEX] = $templateInstanceIndex;

        // Expose the graph subject entry so `source_entry.{handle}` resolves inside
        // nested property Antlers when the live scope only carries replicator row
        // keys (see SchemaThingRefsResolver::getFieldValueFromAntlersContext).
        if (
            $contextEntity instanceof EntryContract
            && ! array_key_exists('source_entry', $antlersContextForProperties)
        ) {
            $antlersContextForProperties['source_entry'] = $contextEntity;
        }

        // Compute the JSON-LD @id for the schema_objects entry
        $nodeId = $this->entryIdToNodeId(
            $entryId,
            $contextEntity,
            $graphEntryIds,
            $visited,
            $entry,
            $properties,
            $templateInstanceIndex
        );

        $node = [
            '@id' => $nodeId,
            '@type' => \count($typeForAtType) === 1 ? (\is_scalar($typeForAtType[0]) ? (string) $typeForAtType[0] : '') : $typeForAtType,
        ];

        // Register this build on the shared stack so nested `schema_template_node`
        // tags for any in-flight ancestor (slot or relationship initiated, not just
        // tag initiated) emit `{"@id":…}` instead of a full rebuild whose body the
        // final dedupe pass would collapse to the same reference.
        SchemaTemplateNodeBuildStack::push($entryId);

        try {
            foreach ($properties as $key => $value) {
                $propertyContext = $antlersContextForProperties;
                $propertyContext[self::ANTLERS_SCHEMA_PROPERTY_KEY] = $key;

                $resolved = $this->parts()->propertyValues->resolvePropertyValue(
                    $value,
                    $contextEntity,
                    $graphEntryIds,
                    $visited,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $propertyContext,
                    $templateInstanceWatermarkBag
                );
                if ($resolved === null) {
                    continue;
                }

                if ($resolved === '') {
                    continue;
                }

                $node[$key] = $resolved;
            }
        } finally {
            SchemaTemplateNodeBuildStack::pop();
        }

        // Merge classifications and identifiers tab values into the node
        $node = $this->schemaClassificationsIdentifiersMerger->merge($entry, $node);

        $this->jsonLdAtIdDeduplication->recordMaterializedFullNodeAtIdsFromFragment(
            $node,
            $materializedFullNodeAtIds
        );

        return $node;
    }

    /**
     * Canonical JSON-LD @id for a schema_objects template entry without building
     * properties.
     *
     * Matches `schemaObjectEntryToNode()` root @id rules (including instance index).
     *
     * @param  string  $entryId  schema_objects entry id
     * @param  EntryContract|Term|null  $contextEntity  Context for @id resolution
     * @param  array<int, string>  $graphEntryIds  Graph slot entry ids
     * @param  array<string, mixed>  $antlersContext  Optional template instance index
     * @param  SchemaTemplateInstanceWatermarkBag|null  $templateInstanceWatermarkBag  Peek-only allocator (must match full build bag)
     * @return string|null Canonical @id, or null when the entry is missing or not schema_objects
     */
    public function previewCanonicalAtIdForSchemaObjectTemplate(
        string $entryId,
        EntryContract|Term|null $contextEntity,
        array $graphEntryIds,
        array $antlersContext = [],
        ?SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag = null
    ): ?string {
        return $this->parts()->canonicalIds->previewCanonicalAtIdForSchemaObjectTemplate($entryId, $contextEntity, $graphEntryIds, $antlersContext, $templateInstanceWatermarkBag);
    }

    /**
     * Build one JSON-LD node from a schema_objects template entry for Antlers tags
     * (e.g. per-asset ImageObject), without a surrounding @graph.
     *
     * @param  string  $templateEntryId  schema_objects entry id
     * @param  EntryContract|Term|null  $contextEntity  Entry or term for property Antlers context
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @return array<string, mixed>|null Node with @id, @type, and resolved properties, or null
     */
    public function buildStandaloneSchemaObjectNode(
        string $templateEntryId,
        EntryContract|Term|null $contextEntity = null,
        array $antlersContext = []
    ): ?array {
        // Isolate emitted-node tracking for standalone calls
        $emittedNodeIds = [];
        $materializedFullNodeAtIds = [];

        // Delegate to the shared implementation with a local map
        return $this->buildStandaloneSchemaObjectNodeSharingEmittedNodeIds(
            $templateEntryId,
            $contextEntity,
            $antlersContext,
            $emittedNodeIds,
            $materializedFullNodeAtIds
        );
    }

    /**
     * Build one standalone JSON-LD node while sharing emitted @id maps with a graph
     * build.
     *
     * Relationship resolution may skip calling this when the target canonical
     * `@id` is already present in `$emittedNodeIds` (compact reference only).
     *
     * @param  string  $templateEntryId  schema_objects entry id
     * @param  EntryContract|Term|null  $contextEntity  Entry or term for property Antlers context
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @param  array<string, bool>  $emittedNodeIds  Canonical @id keys for nested dedupe (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Full nodes known after shared dedupe (by reference)
     * @param  array<int, string>|null  $graphEntryIdsOverride  When set (e.g., from {@see SchemaTemplateEmitContext}), use for @id / watermark
     *                                                          anchor instead of resolving from `$contextEntity`
     * @param  SchemaTemplateInstanceWatermarkBag|null  $templateInstanceWatermarkBagOverride  When set, share this bag with nested emission
     * @return array<string, mixed>|null Node with @id, @type, and resolved properties, or null
     */
    public function buildStandaloneSchemaObjectNodeSharingEmittedNodeIds(
        string $templateEntryId,
        EntryContract|Term|null $contextEntity,
        array $antlersContext,
        array &$emittedNodeIds,
        array &$materializedFullNodeAtIds,
        ?array $graphEntryIdsOverride = null,
        ?SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBagOverride = null
    ): ?array {
        // Resolve the context slot @id set (so thing_* properties can emit @id refs)
        // and the entity's own business node id (its main_content slot) for subtype
        // @type scoping. A nested/override build carrying $graphEntryIdsOverride is a
        // thing_* ref to another entity, never this entity's own business node, so
        // it must not derive a subtype @type, and skipping the resolve there avoids a
        // per-nested-node cascade resolve on a hot path. A true standalone
        // build resolves the cascade once and takes both from it.
        if ($graphEntryIdsOverride !== null) {
            $graphEntryIds = $graphEntryIdsOverride;
            $ownBusinessNodeEntryId = null;
        } elseif ($contextEntity === null) {
            $graphEntryIds = [];
            $ownBusinessNodeEntryId = null;
        } else {
            $resolvedCascade = $this->cascadeService->resolve($contextEntity);
            $graphEntryIds = $this->graphSlotEntryIdsFromResolvedCascade($resolvedCascade);
            $ownBusinessNodeEntryId = $this->normalizeEntryId($resolvedCascade['main_content_entry']);

            // Unset local variables to free memory
            unset(
                $resolvedCascade
            );
        }

        // Initialize the emitted entry ids array
        $emittedEntryIds = [];

        $templateInstanceWatermarkBag = $templateInstanceWatermarkBagOverride ?? new SchemaTemplateInstanceWatermarkBag;

        // Build the node
        $node = $this->schemaObjectEntryToNode(
            $templateEntryId,
            $contextEntity,
            $graphEntryIds,
            [],
            $emittedEntryIds,
            $emittedNodeIds,
            $materializedFullNodeAtIds,
            $antlersContext,
            $templateInstanceWatermarkBag,
            $ownBusinessNodeEntryId
        );

        // Unset local variables to free memory
        unset(
            $emittedEntryIds,
            $graphEntryIds
        );

        // Return the built node
        return $node;
    }

    /**
     * Build JSON for one or more schema_objects template ids for the
     * `schema_template_node` Antlers tag.
     *
     * When `$emitContext` is from property template parsing, later full nodes
     * with the same JSON-LD `@id` collapse to compact `{"@id":…}` objects.
     * When a template embeds the tag for its own schema_objects id while that
     * node is still building, output is only `{"@id":…}` (see
     * SchemaTemplateNodeBuildStack) so property values like `affiliation` can
     * reference the same entry without infinite recursion.
     * When `$emitContext` is null, uses isolated emit maps and the current
     * route entity so the tag works outside embedded schema templates.
     *
     * @param  array<int, string>  $templateEntryIds  schema_objects entry ids
     * @param  SchemaTemplateEmitContext|null  $emitContext  Shared emit maps from the active graph build, or null for standalone
     * @param  array<string, mixed>  $antlersContext  Optional keys merged into property template context (e.g. template instance index)
     * @return string JSON object, JSON array of objects, or empty string
     */
    public function buildSchemaTemplateNodeJsonForTag(
        array $templateEntryIds,
        ?SchemaTemplateEmitContext $emitContext,
        array $antlersContext = []
    ): string {
        // Normalize template ids to unique non-empty strings; they are only walked,
        // so the keys need no reindex
        $templateEntryIds = array_unique(
            array_filter(
                $templateEntryIds,
                static fn (string $id): bool => $id !== ''
            )
        );

        // Return empty output when no ids remain
        if ($templateEntryIds === []) {
            // Unset local variables to free up memory
            unset(
                $templateEntryIds
            );

            return '';
        }

        // Use shared emit maps when the tag runs inside schema property Antlers
        $isNested = $emitContext instanceof SchemaTemplateEmitContext;
        if ($isNested) {
            $contextEntity = $emitContext->contextEntity;
            $graphEntryIds = $emitContext->graphEntryIds;
            $emittedEntryIds = &$emitContext->emittedEntryIds;
            $emittedNodeIds = &$emitContext->emittedNodeIds;
            $materializedFullNodeAtIds = &$emitContext->materializedFullNodeAtIds;
            $templateInstanceWatermarkBag = $emitContext->templateInstanceWatermarkBag;
        } else {
            // Initialize fresh emit lists for standalone resolution
            $emittedEntryIds = [];
            $emittedNodeIds = [];
            $materializedFullNodeAtIds = [];
            $contextEntity = $this->resolveEntity();
            $graphEntryIds = $this->resolveGraphEntryIdsForEntity($contextEntity);
            $templateInstanceWatermarkBag = new SchemaTemplateInstanceWatermarkBag;
        }

        // Collect encoded nodes in request order
        $built = [];

        // Build each template id as a node with shared dedupe
        foreach ($templateEntryIds as $templateEntryId) {
            // Emit only an @id reference when this id is already being built
            // (e.g. template embeds schema_template_node for its own entry id)
            if (SchemaTemplateNodeBuildStack::contains($templateEntryId)) {
                $atId = $this->parts()->canonicalIds->canonicalAtIdForReentrantSchemaTemplateNode(
                    $templateEntryId
                );
                $built[] = ['@id' => $atId];
                // Unset local variables to free up memory
                unset(
                    $atId
                );

                continue;
            }

            SchemaTemplateNodeBuildStack::push($templateEntryId);

            try {
                // Skip full template expansion when this @id was already emitted in the graph
                if ($isNested) {
                    // A validated type_override changes only the node @type, never its @id.
                    // The coordinator compacts only when a full body for the @id is already
                    // materialized in merged output, and final dedupe collapses any later
                    // full body for the same @id (overridden @type included) to a bare
                    // reference, so a full build here is pure wasted compose time even
                    // with type_override.
                    // When no full body exists yet the coordinator returns null and the
                    // full build below still lets the overridden @type survive.
                    $compactRef = $this->schemaObjectEmissionCoordinator
                        ->tryCompactReferenceIfSchemaObjectAlreadyFullyEmitted(
                            $this,
                            $templateEntryId,
                            $emittedNodeIds,
                            $materializedFullNodeAtIds,
                            $contextEntity,
                            $graphEntryIds,
                            $antlersContext,
                            $templateInstanceWatermarkBag
                        );

                    // Append the reference and continue when the fast path applies
                    if ($compactRef !== null) {
                        $built[] = $compactRef;

                        // Unset local variables to free up memory
                        unset(
                            $compactRef
                        );

                        continue;
                    }
                }

                // Resolve a full node from the schema_objects entry
                $node = $this->schemaObjectEntryToNode(
                    $templateEntryId,
                    $contextEntity,
                    $graphEntryIds,
                    [],
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $antlersContext,
                    $templateInstanceWatermarkBag
                );

                // Skip ids that do not resolve to a node
                if ($node === null) {
                    continue;
                }

                // Collapse duplicate @id full objects to references
                $node = $this->jsonLdAtIdDeduplication->dedupeWithSharedEmitMapAndDecodeFirstFullRetention(
                    $node,
                    $emittedNodeIds
                );

                // Register canonical @id on the shared map when this tag emitted a
                // full node (nested dedupe no longer persists new ids; see
                // SchemaJsonLdAtIdDeduplication).
                if (
                    \is_array($node)
                    && isset($node['@type'])
                ) {
                    /** @var array<string, mixed> $node */
                    $this->schemaObjectEmissionCoordinator->recordFullSchemaObjectNode(
                        $emittedNodeIds,
                        $node
                    );

                    // Append entry id when not already tracked for thing_* refs
                    if (! \in_array($templateEntryId, $emittedEntryIds, true)) {
                        $emittedEntryIds[] = $templateEntryId;
                    }
                }

                // Append the resolved fragment
                $built[] = $node;

                // Unset local variables to free up memory
                unset(
                    $node
                );
            } finally {
                SchemaTemplateNodeBuildStack::pop();
            }
        }

        // Return empty string when every id failed to resolve
        if ($built === []) {
            // Unset local variables to free up memory
            unset(
                $built,
                $emitContext,
                $templateEntryIds
            );

            return '';
        }

        // Encode a single object or a list when multiple ids were requested
        $payload = \count($built) === 1 ? $built[0] : $built;

        // Serialize to JSON for Antlers output
        $json = $this->encodeJsonLdForScript($payload);

        // Unset local variables to free up memory
        unset(
            $built,
            $payload,
            $templateEntryIds
        );

        return $json !== false ? $json : '';
    }

    /**
     * Resolve current context slot entry ids for graph-style @id references.
     *
     * @param  EntryContract|Term|null  $entity  Current route entity
     * @return array<int, string> Non-empty schema_object entry ids from slots
     */
    protected function resolveGraphEntryIdsForEntity(
        EntryContract|Term|null $entity
    ): array {
        // Check if no entity is available for cascade resolution.
        if ($entity === null) {
            // Return an empty array to signal no entity is available for cascade resolution
            return [];
        }

        // Build slot entry ids from the resolved schema-template cascade.
        return $this->graphSlotEntryIdsFromResolvedCascade(
            $this->cascadeService->resolve($entity)
        );
    }

    /**
     * Build the graph slot @id set from an already-resolved schema-template cascade.
     *
     * Shared by {@see self::resolveGraphEntryIdsForEntity()} and the standalone
     * build path so a single `cascadeService->resolve()` yields both the slot set
     * and the context entity's own business node id (its `main_content` slot).
     *
     * @param  array<string, mixed>  $resolved  Result of {@see SchemaTemplatesCascadeService::resolve()}
     * @return array<int, string> Non-empty schema_object entry ids from the four slots
     */
    private function graphSlotEntryIdsFromResolvedCascade(array $resolved): array
    {
        return array_values(
            array_unique(
                array_filter(
                    [
                        $this->normalizeEntryId($resolved['subject_entry'] ?? null),
                        $this->normalizeEntryId($resolved['website_entry'] ?? null),
                        $this->normalizeEntryId($resolved['webpage_entry'] ?? null),
                        $this->normalizeEntryId($resolved['main_content_entry'] ?? null),
                    ],
                    fn (?string $entryId): bool => \is_string($entryId) && $entryId !== ''
                )
            )
        );
    }

    /**
     * Return the canonical JSON-LD @id for a schema_objects entry (single source of
     * truth).
     *
     * Uses the effective schema (after structure inheritance and mode:
     * inherit/custom/disable) so that url respects inherit (use parent url), custom
     * (use value), or disable. Base URL Fallback is the entry's site root or '/'.
     *
     * @param  EntryModel  $entry  A schema_objects collection entry
     * @return string Full @id (e.g. https://example.test/#uuid) or fragment-only #uuid
     */
    public function getCanonicalAtIdForSchemaEntry(EntryModel $entry): string
    {
        return $this->parts()->canonicalIds->getCanonicalAtIdForSchemaEntry($entry);
    }

    /**
     * Compute the JSON-LD @id for a schema_objects entry (base URL + fragment).
     *
     * For schema_objects entries uses getCanonicalAtIdForSchemaEntry; otherwise
     * uses the entry's schema.properties.url if present, else context entity url.
     * Fragment is stripped from the base; result is baseUrl.'#'.entryId or
     * '#'.entryId.
     *
     * @param  string  $entryId  Entry id (from schema_objects collection)
     * @param  EntryContract|Term|null  $contextEntity  Current entry/term for Antlers/url fallback
     * @param  array<int, string>  $graphEntryIds  Entry ids already in the graph
     * @param  array<int, string>  $visitedIds  Entry ids being built (avoid cycles)
     * @param  EntryModel|null  $entry  Optional pre-loaded entry to avoid duplicate load
     * @param  array<string, mixed>|null  $properties  Optional schema.properties when $entry given
     * @param  ?int  $templateInstanceIndex  When set (>= 0), append -{index} to the fragment id
     * @return string Full @id (e.g. https://example.test/#uuid) or fragment-only #uuid
     */
    protected function entryIdToNodeId(
        string $entryId,
        EntryContract|Term|null $contextEntity,
        array $graphEntryIds,
        array $visitedIds,
        ?EntryModel $entry = null,
        ?array $properties = null,
        ?int $templateInstanceIndex = null
    ): string {
        return $this->parts()->canonicalIds->entryIdToNodeId($entryId, $contextEntity, $graphEntryIds, $visitedIds, $entry, $properties, $templateInstanceIndex);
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
        return $this->parts()->contextBuilder->buildFlattenedSchemaAntlersContextFromDataObject($contextEntity);
    }

    /**
     * Get the schema_objects entry for a slot for the current webpage context.
     *
     * Resolves the current entry/term from the route, runs the cascade, and
     * returns the Entry for the requested slot (subject, website, webpage,
     * main_content). For use in Antlers (e.g. in the schema_object fieldtype's
     * Antlers set) so you can reference the slot entry's data.
     *
     * @param  string  $slot  Slot type: subject, website, webpage, or main_content
     * @return EntryContract|null The schema_objects entry for that slot, or null
     */
    public function getSlotEntryForCurrentContext(string $slot): ?EntryContract
    {
        if (Statamic::isCpRoute()) {
            return null;
        }

        $entity = $this->resolveEntity();
        if ($entity === null) {
            return null;
        }

        $resolved = $this->cascadeService->resolve($entity);
        $key = match ($slot) {
            'subject' => 'subject_entry',
            'website' => 'website_entry',
            'webpage' => 'webpage_entry',
            'main_content' => 'main_content_entry',
            default => null,
        };

        if ($key === null) {
            return null;
        }

        $entryId = $this->normalizeEntryId($resolved[$key]);
        if ($entryId === null || $entryId === '') {
            return null;
        }

        // The entry repository returns an entry or null
        return EntryFacade::find($entryId);
    }

    /**
     * Resolve current entry or term from the route or request URL.
     *
     * Custom Statamic routes (e.g., entries/{entry}) pass the entity as the
     * 'data' route parameter. Content-routed URLs (e.g., /collection/slug) are
     * resolved by Statamic via the request URL; for structure collections
     * Statamic returns a Page, which we resolve to the underlying Entry.
     */
    protected function resolveEntity(): EntryContract|Term|null
    {
        $data = request()->route()?->parameter('data');

        if ($data instanceof EntryContract || $data instanceof Term) {
            return $data;
        }

        // Content-routed pages: resolve entity from current request URL
        $data = Data::findByRequestUrl(request()->url());

        // ---
        // Structure collections: Statamic returns a Page (which implements Entry);
        // resolve to the actual Entry so the cascade and providers get
        // collection/blueprint
        // ---
        if ($data instanceof Page) {
            return EntryFacade::find($data->id());
        }

        if ($data instanceof EntryContract || $data instanceof Term) {
            return $data;
        }

        return null;
    }
}
