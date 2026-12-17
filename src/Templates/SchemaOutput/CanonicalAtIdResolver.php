<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\URL;
use Statamic\Statamic;
use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

/**
 * Resolves the canonical `@id` of a schema object entry, including the site root, the
 * template instance index and the re-entrant node case.
 */
class CanonicalAtIdResolver
{
    public function __construct(
        private readonly EffectiveSchemaResolver $effectiveSchema,
        private readonly TemplateInstanceWatermarks $watermarks,
        private readonly PropertyValueResolver $propertyValues,
    ) {}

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
        $effectiveSchema = $this->effectiveSchema->getEffectiveSchema($entry, []);
        $rawEntryId = $entry->id();
        $entryId = \is_scalar($rawEntryId) ? (string) $rawEntryId : '';
        $baseUrl = null;

        if ($effectiveSchema !== null && isset($effectiveSchema['properties']['url'])) {
            $emittedEntryIdsForUrl = [];
            $emittedNodeIdsForUrl = [];
            $materializedForUrl = [];
            $resolvedUrl = $this->propertyValues->resolvePropertyValue(
                $effectiveSchema['properties']['url'],
                $entry,
                [],
                [$entryId],
                $emittedEntryIdsForUrl,
                $emittedNodeIdsForUrl,
                $materializedForUrl,
                []
            );

            // An empty url falls back to the site root below like no url
            if (\is_string($resolvedUrl)) {
                $hashAt = strpos($resolvedUrl, '#');
                $baseUrl = $hashAt === false ? $resolvedUrl : substr($resolvedUrl, 0, $hashAt);
            }
        }

        if ($baseUrl === null || $baseUrl === '') {
            $baseUrl = $this->siteRootForEntry($entry);
        }

        // An empty base leaves the fragment-only `#id`
        $nodeId = $baseUrl.'#'.$entryId;

        // Unset local variables to free up memory
        unset(
            $baseUrl,
            $effectiveSchema
        );

        return $nodeId;
    }

    /**
     * Return the site absolute URL for an entry (@id fallback base URL).
     *
     * @param  EntryModel  $entry  Entry that may have a site
     * @return string Site absolute URL, or '/' if none
     */
    protected function siteRootForEntry(
        EntryModel $entry
    ): string {
        // Get the entry's site; a missing one is not an object, and falls through to
        // the root path below
        $site = $entry->site();

        // Initialize the site URL value as null
        $url = null;

        // Check if the site supports absolute URL retrieval
        if (\is_object($site) && method_exists($site, 'absoluteUrl')) {
            // Get the site's absolute URL
            $url = $site->absoluteUrl();
        } elseif (\is_object($site) && method_exists($site, 'url')) {
            // Fallback to the site's configured URL
            $url = $site->url();
        }

        // Check if the URL is not a string or is empty
        if (
            ! \is_string($url)
            || $url === ''
        ) {
            // Return '/' to signal no site root is available
            return '/';
        }

        // Return the site URL as the fallback @id base
        return $url;
    }

    /**
     * Canonical JSON-LD @id for a re-entrant `schema_template_node` emit.
     *
     * Skips getCanonicalAtIdForSchemaEntry and property `url` resolution so
     * Antlers inside those paths cannot recurse when a template references
     * itself. Matches the site-root + `#entryId` fallback used when no usable
     * `url` is available.
     *
     * @param  string  $entryId  schema_objects (or other) entry id
     */
    public function canonicalAtIdForReentrantSchemaTemplateNode(
        string $entryId
    ): string {
        // Load the entry when Statamic can resolve it by id
        $entry = EntryFacade::find($entryId);

        // Fall back to fragment-only id when the entry is missing
        if (! $entry instanceof EntryModel) {
            return '#'.$entryId;
        }

        // Delegate non-schema_objects entries to the shared @id rules
        if ($entry->collectionHandle() !== SchemaObjectsCollection::handle()) {
            $out = $this->entryIdToNodeId(
                $entryId,
                null,
                [],
                [],
                $entry
            );

            // Unset local variables to free up memory
            unset(
                $entry
            );

            return $out;
        }

        // Build the same base + fragment shape as getCanonicalAtIdForSchemaEntry
        // without resolving schema.properties.url; an empty base leaves `#id`
        $baseUrl = $this->siteRootForEntry($entry);

        // Unset local variables to free up memory
        unset(
            $entry
        );

        return $baseUrl.'#'.$entryId;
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
    public function entryIdToNodeId(
        string $entryId,
        EntryContract|Term|null $contextEntity,
        array $graphEntryIds,
        array $visitedIds,
        ?EntryModel $entry = null,
        ?array $properties = null,
        ?int $templateInstanceIndex = null
    ): string {
        if (! $entry instanceof Entry) {
            $entry = EntryFacade::find($entryId);
            if (! $entry instanceof EntryModel) {
                return '#'.$entryId;
            }
        }

        if ($entry->collectionHandle() === SchemaObjectsCollection::handle()) {
            // Get the canonical @id for the schema_objects entry
            $canonical = $this->getCanonicalAtIdForSchemaEntry($entry);

            // Check if template instance index should suffix the canonical @id
            if (
                $templateInstanceIndex !== null
                && $templateInstanceIndex >= 0
            ) {
                // Append instance index for repeated use of the same template entry
                return $this->appendTemplateInstanceIndexToCanonicalAtId(
                    $canonical,
                    $templateInstanceIndex
                );
            }

            // Return the canonical @id
            return $canonical;
        }

        if ($properties === null) {
            $schema = $entry->get('schema');
            if (! \is_array($schema) || ! isset($schema['properties']) || ! \is_array($schema['properties'])) {
                return '#'.$entryId;
            }

            $properties = $schema['properties'];
        }

        $visited = array_merge($visitedIds, [$entryId]);
        $baseUrl = null;
        if (isset($properties['url'])) {
            $emittedEntryIdsForUrl = [];
            $emittedNodeIdsForUrl = [];
            $materializedForUrl = [];
            $resolvedUrl = $this->propertyValues->resolvePropertyValue(
                $properties['url'],
                $contextEntity,
                $graphEntryIds,
                $visited,
                $emittedEntryIdsForUrl,
                $emittedNodeIdsForUrl,
                $materializedForUrl,
                []
            );
            if (\is_string($resolvedUrl) && $resolvedUrl !== '') {
                $baseUrl = $resolvedUrl;
            }
        }

        // An empty context url leaves the fragment-only `#id`, like no url
        if ($baseUrl === null && $contextEntity !== null && method_exists($contextEntity, 'url')) {
            $contextUrl = $contextEntity->url();
            if (\is_string($contextUrl)) {
                $baseUrl = $contextUrl;
            }
        }

        if ($baseUrl !== null) {
            $hashAt = strpos($baseUrl, '#');
            $baseUrl = $hashAt === false ? $baseUrl : substr($baseUrl, 0, $hashAt);
        }

        $rawResolvedEntryId = $entry->id();
        // The id is only joined into a string, which converts a scalar the same way
        // @pest-mutate-ignore: RemoveStringCast
        $resolvedEntryId = \is_scalar($rawResolvedEntryId) ? (string) $rawResolvedEntryId : '';
        $nodeId = ($baseUrl ?? '').'#'.$resolvedEntryId;

        // Unset local variables to free up memory
        unset(
            $baseUrl,
            $entry,
            $properties,
            $visited
        );

        return $nodeId;
    }

    /**
     * Append -{index} to the URL fragment of a canonical @id (or to the whole id
     * when no fragment is present).
     *
     * @param  string  $canonicalAtId  Full @id such as https://example/#uuid
     * @param  int  $index  Non-negative instance index
     * @return string @id with `-{index}` applied to the fragment after the last `#`, or appended to
     *                the whole string when no `#` is present
     */
    protected function appendTemplateInstanceIndexToCanonicalAtId(
        string $canonicalAtId,
        int $index
    ): string {
        // Find the last fragment delimiter in the canonical @id
        $hashPos = strrpos(
            $canonicalAtId,
            '#'
        );

        // Check if no fragment delimiter exists
        if ($hashPos === false) {
            // Append index suffix directly to the canonical @id
            return sprintf('%s-%d', $canonicalAtId, $index);
        }

        // ---
        // Split base and fragment at the last #
        // ---

        // Extract the substring from the start through and including the last `#`
        $beforeHash = substr(
            $canonicalAtId,
            0,
            $hashPos + 1
        );

        // Extract the fragment after that `#`
        $fragment = substr(
            $canonicalAtId,
            $hashPos + 1
        );

        // Check if fragment is empty
        if ($fragment === '') {
            // Append numeric index after the lone hash
            return sprintf('%s%d', $beforeHash, $index);
        }

        // Suffix fragment with instance index
        return sprintf('%s%s-%d', $beforeHash, $fragment, $index);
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
        // Load the entry when Statamic can resolve it by id
        $entry = EntryFacade::find($entryId);

        // Reject missing entries
        if (! $entry instanceof EntryModel) {
            // Unset local variables to free up memory
            unset(
                $entry
            );

            return null;
        }

        // Limit preview to schema_objects templates
        if ($entry->collectionHandle() !== SchemaObjectsCollection::handle()) {
            // Unset local variables to free up memory
            unset(
                $entry
            );

            return null;
        }

        // ---
        // Match {@see SchemaOutputService::schemaObjectEntryToNode()} root @id (peek; do not commit
        // watermark)
        // ---
        $templateInstanceIndex = $this->watermarks->resolveEffectiveTemplateInstanceIndexForWatermark(
            $entryId,
            $contextEntity,
            $graphEntryIds,
            $antlersContext,
            $templateInstanceWatermarkBag,
            false
        );

        // Compute the same @id string the full node builder would use at the root
        $atId = $this->entryIdToNodeId(
            $entryId,
            $contextEntity,
            $graphEntryIds,
            [],
            $entry,
            null,
            $templateInstanceIndex
        );

        // Unset local variables to free up memory
        unset(
            $entry,
            $templateInstanceIndex
        );

        return $atId;
    }
}
