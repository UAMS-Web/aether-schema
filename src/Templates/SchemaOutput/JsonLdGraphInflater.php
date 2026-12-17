<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Closure;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

/**
 * Replaces a bare `@id` reference in the JSON-LD graph with the full node when the graph
 * holds no full node for that id.
 */
class JsonLdGraphInflater
{
    /**
     * @param  Closure(string, EntryContract|Term|null, array<int, string>, array<int, string>, array<int, string>, array<string, bool>, array<string, bool>, array<string, mixed>, SchemaTemplateInstanceWatermarkBag|null, string|null=): (array<string, mixed>|null)  $buildNode  `SchemaOutputService::schemaObjectEntryToNode()`, injected because that member and this class call each other
     */
    public function __construct(
        private readonly SchemaJsonLdAtIdDeduplication $jsonLdAtIdDeduplication,
        private readonly TemplateInstanceWatermarks $watermarks,
        private readonly Closure $buildNode,
    ) {}

    /**
     * Inline bare `{"@id":…}` objects when no full JSON-LD node for that @id exists
     * anywhere in the graph, by resolving a schema_objects UUID fragment (with
     * optional `-{instance}` suffix) and calling
     * {@see SchemaOutputService::schemaObjectEntryToNode()}.
     *
     * @param  array<int, mixed>  $graph  Top-level @graph list (by reference)
     * @param  array<int, string>  $graphEntryIds  Slot entry ids for canonical @id rules
     * @param  array<int, string>  $emittedEntryIds  Shared emit entry list (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Shared emitted-node map (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Compact gate map (by reference)
     */
    public function inflateBareAtIdReferencesMissingFullNodesInGraph(
        array &$graph,
        EntryContract|Term $entity,
        array $graphEntryIds,
        array &$emittedEntryIds,
        array &$emittedNodeIds,
        array &$materializedFullNodeAtIds,
        SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag
    ): void {
        $fullIdsPresent = [];
        foreach ($graph as $root) {
            $this->jsonLdAtIdDeduplication->recordMaterializedFullNodeAtIdsFromFragment(
                $root,
                $fullIdsPresent
            );
        }

        foreach ($graph as &$root) {
            $this->inflateBareAtIdMissingFullRecursive(
                $root,
                $fullIdsPresent,
                $entity,
                $graphEntryIds,
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds,
                $templateInstanceWatermarkBag
            );
        }

        unset(
            $fullIdsPresent,
            $root
        );
    }

    /**
     * @param  array<string, bool>  $fullIdsPresent  @id keys that already have a full object in the tree
     * @param  array<int, string>  $graphEntryIds  Slot entry ids for canonical @id rules
     * @param  array<int, string>  $emittedEntryIds  Shared emit entry list (by reference)
     * @param  array<string, bool>  $emittedNodeIds  Shared emitted-node map (by reference)
     * @param  array<string, bool>  $materializedFullNodeAtIds  Compact gate map (by reference)
     */
    private function inflateBareAtIdMissingFullRecursive(
        mixed &$value,
        array &$fullIdsPresent,
        EntryContract|Term $entity,
        array $graphEntryIds,
        array &$emittedEntryIds,
        array &$emittedNodeIds,
        array &$materializedFullNodeAtIds,
        SchemaTemplateInstanceWatermarkBag $templateInstanceWatermarkBag
    ): void {
        if (! \is_array($value)) {
            return;
        }

        if (! array_is_list($value)) {
            /** @var array<string, mixed> $value */
            if ($this->isBareJsonLdAtIdReferenceArray($value)) {
                $atId = $value['@id'];
                if (! isset($fullIdsPresent[$atId])) {
                    $parsed = $this->watermarks->parseSchemaObjectsEntryIdAndTemplateInstanceIndexFromAtId(
                        $atId
                    );
                    if ($parsed !== null) {
                        $entryModel = EntryFacade::find($parsed['entry_id']);
                        if (
                            $entryModel instanceof EntryModel
                            && $entryModel->collectionHandle() === SchemaObjectsCollection::handle()
                        ) {
                            $antlersContext = [];
                            if ($parsed['instance_index'] !== null) {
                                $antlersContext[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX] = $parsed['instance_index'];
                            }

                            $built = ($this->buildNode)(
                                $parsed['entry_id'],
                                $entity,
                                $graphEntryIds,
                                [],
                                $emittedEntryIds,
                                $emittedNodeIds,
                                $materializedFullNodeAtIds,
                                $antlersContext,
                                $templateInstanceWatermarkBag
                            );
                            if (
                                \is_array($built)
                                && isset($built['@type'])
                            ) {
                                $value = $built;
                                $this->jsonLdAtIdDeduplication->recordMaterializedFullNodeAtIdsFromFragment(
                                    $built,
                                    $fullIdsPresent
                                );
                            }
                        }
                    }
                }
            }

            foreach ($value as $k => &$child) {
                if ($k === '@id') {
                    continue;
                }

                $this->inflateBareAtIdMissingFullRecursive(
                    $child,
                    $fullIdsPresent,
                    $entity,
                    $graphEntryIds,
                    $emittedEntryIds,
                    $emittedNodeIds,
                    $materializedFullNodeAtIds,
                    $templateInstanceWatermarkBag
                );
            }

            unset(
                $child,
                $k
            );

            return;
        }

        foreach ($value as &$item) {
            $this->inflateBareAtIdMissingFullRecursive(
                $item,
                $fullIdsPresent,
                $entity,
                $graphEntryIds,
                $emittedEntryIds,
                $emittedNodeIds,
                $materializedFullNodeAtIds,
                $templateInstanceWatermarkBag
            );
        }

        unset($item);
    }

    /**
     * Whether the map is a bare JSON-LD node reference (`@id` only, no `@type`).
     *
     * @param  array<string, mixed>  $value  Candidate associative array
     *
     * @phpstan-assert-if-true array{'@id': string}  $value
     */
    private function isBareJsonLdAtIdReferenceArray(array $value): bool
    {
        if (\count($value) !== 1) {
            return false;
        }

        // An empty @id parses to no schema object, so it needs no check here
        return isset($value['@id'])
            && \is_string($value['@id'])
            && ! isset($value['@type']);
    }
}
