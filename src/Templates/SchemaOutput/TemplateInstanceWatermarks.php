<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry;
use Statamic\Facades\Parse;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

/**
 * Tracks the instance index of each schema template emitted in one build, so a template
 * emitted repeatedly gets distinct `@id` fragments, and replays that bookkeeping for a
 * cached node fragment.
 */
class TemplateInstanceWatermarks
{
    /**
     * Parse a non-negative template instance index from Antlers context overrides.
     *
     * @param  array<string, mixed>  $antlersContext  Optional Antlers context overrides
     * @return ?int Non-negative index when the reserved key holds a valid int or integer-like
     *              string; null when absent, negative, or not numeric
     */
    protected function parseTemplateInstanceIndexFromAntlersContext(
        array $antlersContext
    ): ?int {
        // Check if the reserved key is missing from context
        if (! \array_key_exists(
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX,
            $antlersContext
        )) {
            // Return null to signal no instance index override
            return null;
        }

        // Read the raw index value from context
        $raw = $antlersContext[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX];

        // ---
        // Normalize numeric strings from Antlers to integers
        // ---

        // Filter a string as an integer; an empty or non-numeric one filters to false,
        // which the check below rejects like the string itself
        if (\is_string($raw)) {
            $raw = filter_var(
                $raw,
                FILTER_VALIDATE_INT
            );
        }

        // Check if the value is not a non-negative integer
        if (
            ! \is_int($raw)
            || $raw < 0
        ) {
            // Return null for invalid index values
            return null;
        }

        // Return the validated instance index
        return $raw;
    }

    /**
     * Stable scope key for template instance allocation (shared context entity).
     */
    protected function scopeEntityIdForTemplateInstanceWatermark(
        EntryContract|Term|null $contextEntity
    ): string {
        if (
            $contextEntity === null
            || ! method_exists($contextEntity, 'id')
        ) {
            return '';
        }

        $id = $contextEntity->id();

        return \is_scalar($id) ? (string) $id : '';
    }

    /**
     * First non-empty graph slot id (typically the subject) used to namespace template
     * instance suffixes across nested context entities whose @id fragments omit those
     * ids.
     *
     * @param  array<int, string>  $graphEntryIds  Graph slot entry ids (anchor = first non-empty)
     */
    protected function templateInstanceWatermarkAllocationAnchor(
        array $graphEntryIds,
        EntryContract|Term|null $contextEntity
    ): string {
        foreach ($graphEntryIds as $slotEntryId) {
            if ($slotEntryId !== '') {
                return $slotEntryId;
            }
        }

        return $this->scopeEntityIdForTemplateInstanceWatermark($contextEntity);
    }

    /**
     * Bag key for template instance watermarking: template id plus allocation anchor.
     *
     * @param  array<int, string>  $graphEntryIds  Graph slot entry ids (anchor = first non-empty)
     */
    protected function templateInstanceWatermarkAllocationKey(
        string $schemaObjectsEntryId,
        array $graphEntryIds,
        EntryContract|Term|null $contextEntity
    ): string {
        return $schemaObjectsEntryId."\0".$this->templateInstanceWatermarkAllocationAnchor(
            $graphEntryIds,
            $contextEntity
        );
    }

    /**
     * Effective template instance index for @id suffixing: when a watermark bag is
     * present and `schema_template_instance_index` is set, uses
     * max(requested, lastCommitted + 1) so repeated requested `0` under the same
     * allocation key still produce distinct fragments; optionally commits the
     * watermark.
     *
     * @param  array<int, string>  $graphEntryIds  Graph slot entry ids (anchor = first non-empty)
     * @param  array<string, mixed>  $antlersContext  Antlers context overrides (template instance index)
     */
    public function resolveEffectiveTemplateInstanceIndexForWatermark(
        string $schemaObjectsEntryId,
        EntryContract|Term|null $contextEntity,
        array $graphEntryIds,
        array $antlersContext,
        ?SchemaTemplateInstanceWatermarkBag $watermarkBag,
        bool $commit
    ): ?int {
        // Null when the context sets no usable index, including no index at all
        $requested = $this->parseTemplateInstanceIndexFromAntlersContext(
            $antlersContext
        );

        if ($requested === null) {
            return null;
        }

        if (! $watermarkBag instanceof SchemaTemplateInstanceWatermarkBag) {
            return $requested;
        }

        $key = $this->templateInstanceWatermarkAllocationKey(
            $schemaObjectsEntryId,
            $graphEntryIds,
            $contextEntity
        );
        // Reuse the index already issued to this replicator row, so a row
        // emitted again keeps one @id and later emits compact to a reference
        $rowIdentity = $this->templateInstanceRowIdentity(
            $contextEntity,
            $requested,
            $antlersContext
        );

        if (
            $rowIdentity !== null
            && isset($watermarkBag->issuedByRowIdentity[$key][$rowIdentity])
        ) {
            return $watermarkBag->issuedByRowIdentity[$key][$rowIdentity];
        }

        // Bump past every index already issued under this allocation key
        $effective = isset($watermarkBag->lastIssuedByKey[$key])
            ? max($requested, $watermarkBag->lastIssuedByKey[$key] + 1)
            : $requested;

        // Commit the watermark, and remember the index for this row
        if ($commit) {
            $watermarkBag->lastIssuedByKey[$key] = $effective;

            if ($rowIdentity !== null) {
                $watermarkBag->issuedByRowIdentity[$key][$rowIdentity] = $effective;
            }
        }

        return $effective;
    }

    /**
     * Identity of the replicator row requesting a template instance: the
     * context entity, the requested index, and the row's own `id`.
     *
     * Returns null when the row carries no `id` of its own (a missing or
     * non-string `id`, or one equal to the context entity's id, which Antlers
     * cascades from the outer scope), so such emits keep a fresh suffix each.
     *
     * @param  int  $requested  Requested `schema_template_instance_index`
     * @param  array<string, mixed>  $antlersContext  Antlers context overrides (the row scope)
     * @return string|null Row identity, or null when the row has no own `id`
     */
    protected function templateInstanceRowIdentity(
        EntryContract|Term|null $contextEntity,
        int $requested,
        array $antlersContext
    ): ?string {
        $rowId = $antlersContext['id'] ?? null;
        $contextEntityId = $this->scopeEntityIdForTemplateInstanceWatermark($contextEntity);

        // Require a row id that is the row's own rather than the outer scope's
        if (
            ! \is_string($rowId)
            || $rowId === ''
            || $rowId === $contextEntityId
        ) {
            return null;
        }

        return $contextEntityId."\0".$requested."\0".$rowId;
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
        // Collect the suffixed full nodes and suffixed references in the fragment
        $fullNodes = [];
        $references = [];
        $this->collectTemplateInstanceAtIdsFromFragment(
            $fragment,
            $fullNodes,
            $references
        );

        // A fragment with no suffixed ids claims nothing an allocation can collide with
        if ($fullNodes === [] && $references === []) {
            return true;
        }

        // Refuse a reference to a suffixed node the fragment does not carry
        foreach (array_keys($references) as $atId) {
            if (! isset($fullNodes[$atId])) {
                return false;
            }
        }

        // Refuse a suffixed node this graph already emitted under the same @id
        foreach (array_keys($fullNodes) as $atId) {
            if (isset($emittedNodeIds[$atId])) {
                return false;
            }
        }

        // Refuse when this graph has no anchor that live allocations share
        $anchor = $this->templateInstanceWatermarkAllocationAnchor(
            $graphEntryIds,
            null
        );

        if ($anchor === '') {
            return false;
        }

        // Move each template's watermark past the highest index the fragment holds
        foreach ($fullNodes as $parsed) {
            $key = $this->templateInstanceWatermarkAllocationKey(
                $parsed['entry_id'],
                $graphEntryIds,
                null
            );

            $watermarkBag->lastIssuedByKey[$key] = isset($watermarkBag->lastIssuedByKey[$key])
                ? max($watermarkBag->lastIssuedByKey[$key], $parsed['instance_index'])
                : $parsed['instance_index'];
        }

        return true;
    }

    /**
     * Collect the template-instance-suffixed `@id`s in a fragment tree.
     *
     * @param  mixed  $value  Fragment subtree
     * @param  array<string, array{entry_id: string, instance_index: int}>  $fullNodes  Suffixed full nodes (with `@type`), by @id (by reference)
     * @param  array<string, true>  $references  Suffixed bare references, by @id (by reference)
     */
    private function collectTemplateInstanceAtIdsFromFragment(
        mixed $value,
        array &$fullNodes,
        array &$references
    ): void {
        // Scalars carry no @id
        if (! \is_array($value)) {
            return;
        }

        // Record this object's @id when it carries an instance suffix
        $atId = $value['@id'] ?? null;

        if (\is_string($atId)) {
            $parsed = $this->parseSchemaObjectsEntryIdAndTemplateInstanceIndexFromAtId($atId);

            if ($parsed !== null && $parsed['instance_index'] !== null) {
                if (isset($value['@type'])) {
                    $fullNodes[$atId] = [
                        'entry_id' => $parsed['entry_id'],
                        'instance_index' => $parsed['instance_index'],
                    ];
                } else {
                    // Only the keys of the reference map are read, so its stored value is never observed
                    // @pest-mutate-ignore: TrueToFalse
                    $references[$atId] = true;
                }
            }
        }

        // Recurse into every child
        foreach ($value as $child) {
            $this->collectTemplateInstanceAtIdsFromFragment(
                $child,
                $fullNodes,
                $references
            );
        }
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
        // Ignore scalar fragments
        if (! \is_array($fragment)) {
            return;
        }

        // Record this fragment when it is a full node with @id and @type
        if (
            isset($fragment['@id'], $fragment['@type'])
            && \is_string($fragment['@id'])
            && $fragment['@id'] !== ''
        ) {
            // Mark the canonical @id as emitted and materialized
            $emittedNodeIds[$fragment['@id']] = true;
            $materializedFullNodeAtIds[$fragment['@id']] = true;

            // Recover a schema_objects entry uuid from the @id fragment
            $parsed = $this->parseSchemaObjectsEntryIdAndTemplateInstanceIndexFromAtId(
                $fragment['@id']
            );

            // Append the uuid to the emitted entry list when newly seen.
            // Entry ids matched here are UUIDs, never numeric strings, so a loose comparison equals the strict one
            // @pest-mutate-ignore: TrueToFalse
            if (
                $parsed !== null
                && ! \in_array($parsed['entry_id'], $emittedEntryIds, true)
            ) {
                $emittedEntryIds[] = $parsed['entry_id'];
            }

            unset($parsed);
        }

        // Recurse into children to record nested full nodes; a scalar child returns
        // at once
        foreach ($fragment as $child) {
            $this->replayEmitSideEffectsFromCachedNodeFragment(
                $child,
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds
            );

            unset($child);
        }
    }

    /**
     * Parse a canonical @id whose fragment is a schema_objects entry UUID, optionally
     * suffixed with `-{instance_index}` for template instance disambiguation.
     *
     * @return array{entry_id: string, instance_index: int|null}|null
     */
    public function parseSchemaObjectsEntryIdAndTemplateInstanceIndexFromAtId(
        string $atId
    ): ?array {
        $hashPos = strrpos(
            $atId,
            '#'
        );
        $fragment = $hashPos === false
            ? $atId
            : substr(
                $atId,
                $hashPos + 1
            );

        // An empty fragment matches neither pattern below
        if (
            preg_match(
                '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})-(\d+)$/i',
                $fragment,
                $matches
            ) === 1
        ) {
            return [
                'entry_id' => $matches[1],
                'instance_index' => (int) $matches[2],
            ];
        }

        if (
            preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                $fragment
            ) === 1
        ) {
            return [
                'entry_id' => $fragment,
                'instance_index' => null,
            ];
        }

        return null;
    }
}
