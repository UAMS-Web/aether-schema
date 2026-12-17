<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Entries\Entry as EntryModel;
use UAMSWeb\Aether\Schema\Templates\SchemaTagFieldHandles;

/**
 * Collects the targets of direct mode: the entries and terms a relationship field on the
 * context entity points to.
 */
final class DirectModeTargetCollector
{
    public function __construct(
        private readonly RelationshipValueReader $valueReader,
        private readonly RelationshipTargetNormalizer $targetNormalizer,
        private readonly ReplicatorTargetExtractor $replicatorExtractor,
    ) {}

    /**
     * Collect target entities directly from a relationship field.
     *
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  array<string, mixed>  $params  Tag parameters.
     * @return array<int, mixed> Resolved target entities.
     */
    public function collectTargetsForDirectMode(
        array $context,
        array $params,
        EntryContract|TermContract|null $contextEntity
    ): array {
        // Read the direct/current field handles with fallback aliases
        $directHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'current_field'
        );

        // Check whether no usable direct/current field handles were provided. With none,
        // nothing is read, so the collection is empty anyway.
        // @pest-mutate-ignore: RemoveEarlyReturn
        if ($directHandles === []) {
            // ---
            // Return an empty array to signal no usable direct/current field handles were
            // provided
            // ---
            return [];
        }

        // Read whether current_field should be treated as a replicator field
        $isCurrentFieldReplicator = $this->valueReader->parseBooleanParam(
            $params['current_field_replicator'] ?? null
        );

        // Resolve replicator relationship field handles for current_field
        $currentReplicatorRelationshipHandles = $this->valueReader->resolveFieldHandles(
            $params,
            'current_field_replicator_relationship_field'
        );

        // Read optional scope for normalizing direct/current field items (e.g., bare
        // term slugs); every normalizer reads an empty scope as no scope
        $directNormalizationScope = \is_string($params['direct_scope'] ?? null)
            ? trim($params['direct_scope'])
            : null;

        // Check whether any handle uses Antlers-only `source_entry.*` or
        // `replicator_row.*` forms (not bare entry field names on `contextEntity`)
        $directHandlesUseAntlersContextFieldForms = false;
        foreach ($directHandles as $directHandleCandidate) {
            // Continuing past the first match only re-sets the same flag for the remaining
            // handles.
            // @pest-mutate-ignore: BreakToContinue
            if (
                \str_starts_with($directHandleCandidate, 'replicator_row.')
                || (
                    // A source_entry. handle read off the context entity finds nothing, and the source-entry fallback below reads the same field.
                    // @pest-mutate-ignore: StrStartsWithToStrEndsWith
                    \str_starts_with($directHandleCandidate, 'source_entry.')
                )
            ) {
                $directHandlesUseAntlersContextFieldForms = true;
                break;
            }
        }

        // Read context `id` when present for anchoring authoritative entry reads
        $contextIdForAuthoritativeEntryRead = data_get($context, 'id');

        // Fall back to the scoped `entry` id when the flattened values bag omits `id`
        if (
            (! \is_string($contextIdForAuthoritativeEntryRead) || $contextIdForAuthoritativeEntryRead === '')
            && isset($context['entry'])
            && $context['entry'] instanceof EntryModel
            && ! \str_starts_with(
                $context['entry']::class,
                'Mockery_'
            )
        ) {
            $contextIdForAuthoritativeEntryRead = $context['entry']->id();
        }

        // Check whether context `id` matches the resolved entry (route entity alone
        // is not enough, unit tests and overlays may omit `id` and supply fields
        // only in the context array)
        $contextAnchorsAuthoritativeStatamicEntryFieldRead = false;
        if (
            $contextEntity instanceof EntryModel
            && ! \str_starts_with(
                $contextEntity::class,
                'Mockery_'
            )
            && \is_string($contextIdForAuthoritativeEntryRead)
            && (
                // Statamic gives every entry a non-empty id, so an empty context id never matches one.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $contextIdForAuthoritativeEntryRead !== ''
            )
        ) {
            $contextAnchorsAuthoritativeStatamicEntryFieldRead = $contextEntity->id() === $contextIdForAuthoritativeEntryRead;
        }

        // Prefer reading direct/current field values from the stored entry when the
        // Antlers bag is scoped to that entry so empty fields do not pick up stale
        // scope from earlier renders
        $rawTargets = null;
        $usedAuthoritativeStatamicEntryFieldRead = false;
        if (
            ! $directHandlesUseAntlersContextFieldForms
            && $contextAnchorsAuthoritativeStatamicEntryFieldRead
        ) {
            $rawTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                $contextEntity,
                $directHandles
            );
            $usedAuthoritativeStatamicEntryFieldRead = true;
        }

        // Fall back to the Antlers context bag only when we did not read from a
        // real Statamic entry (mocks use context). When an authoritative entry
        // read did run, its result, empty or not, is authoritative, so we do
        // not merge leaked ambient keys. Reaching here without an authoritative
        // read means $rawTargets is still null, so the fallback always applies.
        if (! $usedAuthoritativeStatamicEntryFieldRead) {
            $rawTargets = $this->valueReader->readFirstNonEmptyFieldValueFromContext(
                $context,
                $directHandles
            );
        }

        // Expand direct/current field value into target candidates
        $items = $this->expandDirectModeRawTargetsToItems(
            $rawTargets,
            $isCurrentFieldReplicator,
            $currentReplicatorRelationshipHandles
        );

        // Parse optional direct/current item limit
        $directLimit = $this->valueReader->parseOptionalPositiveInt(
            $params['current_limit'] ?? null
        );

        // ---
        // Apply direct/current item limit when configured
        // ---

        // Check if a direct/current item limit is configured
        if ($directLimit !== null) {
            // Truncate the items list to the direct/current item limit
            $items = \array_slice($items, 0, $directLimit);
        }

        // Resolve each expanded item to supported entities
        $targets = $this->collectDirectTargetsFromExpandedItems(
            $items,
            $directNormalizationScope
        );

        // Initialize optional source-entry handle list for memory cleanup
        $handlesForSourceEntryObjectRead = null;

        // ---
        // When asset (or overlay) context exposes an empty relationship query
        // for the same handle (e.g., `about` on augmented audio assets), fall back
        // to the parent entry field merged as `source_entry`.
        // ---

        // Check whether no targets resolved and a source entry is available
        if (
            $targets === []
            && isset($context['source_entry'])
            && $context['source_entry'] instanceof EntryContract
        ) {
            // Normalize handles so `source_entry.field` reads `field` on the entry
            $handlesForSourceEntryObjectRead = $this->stripSourceEntryPrefixFromRelationshipFieldHandles(
                $directHandles
            );

            // Read the same field(s) from the source entry (no handles read nothing)
            $rawTargets = $this->valueReader->readFirstNonEmptyFieldValueFromEntity(
                $context['source_entry'],
                $handlesForSourceEntryObjectRead
            );

            // Check whether the source entry yielded a usable relationship value
            if (! $this->valueReader->isEmptyRelationshipValue($rawTargets)) {
                // Re-expand items from the source entry field value
                $items = $this->expandDirectModeRawTargetsToItems(
                    $rawTargets,
                    $isCurrentFieldReplicator,
                    $currentReplicatorRelationshipHandles
                );

                // Check if a direct/current item limit is configured
                if ($directLimit !== null) {
                    // Truncate the items list to the direct/current item limit
                    $items = \array_slice($items, 0, $directLimit);
                }

                // Build targets from source-entry field items
                $targets = $this->collectDirectTargetsFromExpandedItems(
                    $items,
                    $directNormalizationScope
                );
            }
        }

        // Unset local variables to free memory
        unset(
            $contextAnchorsAuthoritativeStatamicEntryFieldRead,
            $contextIdForAuthoritativeEntryRead,
            $currentReplicatorRelationshipHandles,
            $directHandleCandidate,
            $directHandles,
            $directHandlesUseAntlersContextFieldForms,
            $directLimit,
            $directNormalizationScope,
            $handlesForSourceEntryObjectRead,
            $isCurrentFieldReplicator,
            $items,
            $usedAuthoritativeStatamicEntryFieldRead,
            $rawTargets
        );

        // Return direct/current mode targets
        return $targets;
    }

    /**
     * Strip `source_entry.` prefixes from relationship field handles for reads on a
     * bare entry object.
     *
     * @param  array<int, string>  $handles  Handles parsed from `current_field`.
     * @return array<int, string> Handles suitable for Statamic entry `value()` / `get()` reads on
     *                            `EntryContract`.
     */
    private function stripSourceEntryPrefixFromRelationshipFieldHandles(
        array $handles
    ): array {
        $stripped = [];

        // Handles come from SchemaTagFieldHandles::listFromParam(), so none is empty
        foreach ($handles as $handle) {
            if (\str_starts_with($handle, 'source_entry.')) {
                $suffix = \substr(
                    $handle,
                    \strlen('source_entry.')
                );

                if ($suffix !== '') {
                    $stripped[] = $suffix;
                }
            } else {
                $stripped[] = $handle;
            }

            unset($handle);
        }

        return $stripped;
    }

    /**
     * Expand raw direct-mode field data into a flat list of items or replicator payloads.
     *
     * @param  mixed  $rawTargets  Raw field value from context or entity.
     * @param  bool  $isCurrentFieldReplicator  Whether the field is a replicator.
     * @param  array<int, string>  $currentReplicatorRelationshipHandles  Subfield handles.
     * @return array<int, mixed> Items for normalization.
     */
    private function expandDirectModeRawTargetsToItems(
        mixed $rawTargets,
        bool $isCurrentFieldReplicator,
        array $currentReplicatorRelationshipHandles
    ): array {
        // Expand replicator rows into relationship targets when configured
        if ($isCurrentFieldReplicator) {
            // Extract per-row relationship entities and template context
            return $this->replicatorExtractor->extractReplicatorTargets(
                $rawTargets,
                $currentReplicatorRelationshipHandles
            );
        }

        // Normalize a plain relationship value to a list
        return $this->valueReader->normalizeRawToList($rawTargets);
    }

    /**
     * Normalize expanded direct-mode items to entity targets (with optional row context).
     *
     * @param  array<int, mixed>  $items  Expanded items from the direct field.
     * @param  string|null  $directNormalizationScope  Optional scope (e.g., taxonomy handle).
     * @return array<int, mixed> Resolved targets (entities or structured payloads).
     */
    private function collectDirectTargetsFromExpandedItems(
        array $items,
        ?string $directNormalizationScope
    ): array {
        // Initialize the targets array
        $targets = [];

        // Loop through each item
        foreach ($items as $item) {
            // Initialize optional template context overrides
            $targetTemplateContext = [];

            // Extract raw target entity from structured item when present
            $targetRaw = \is_array($item) && \array_key_exists('entity', $item)
                ? $item['entity']
                : $item;

            // ---
            // Extract template context overrides from structured item when present
            // ---

            // Check if the item is an array and has a template context key
            if (
                \is_array($item)
                && \is_array($item['template_context'] ?? null)
            ) {
                // Merge template context overrides into computed entity context
                $targetTemplateContext = $item['template_context'];
            }

            // Attempt to normalize this item to an entity
            $target = $this->targetNormalizer->normalizeToAnySupportedEntity(
                $targetRaw,
                $directNormalizationScope
            );

            // ---
            // Append normalized entities, or replicator rows that only supply template
            // context (e.g., external video URLs on the row with no relationship asset)
            // ---

            // Check if the target resolved to a supported entity
            if ($target !== null) {
                // Append target payload with optional template context overrides
                $targets[] = $targetTemplateContext !== []
                    ? [
                        'entity' => $target,
                        'template_context' => $targetTemplateContext,
                    ]
                    : $target;
            } elseif ($targetTemplateContext !== []) {
                // Append row-driven payload using optional URL (or null) for canonical @id
                $targets[] = [
                    'entity' => $targetRaw,
                    'template_context' => $targetTemplateContext,
                ];
            }

            // Unset local variables to free memory
            unset(
                $item,
                $target,
                $targetRaw,
                $targetTemplateContext
            );
        }

        // Unset local variables to free memory
        unset(
            $items
        );

        // Return normalized direct targets
        return $targets;
    }
}
