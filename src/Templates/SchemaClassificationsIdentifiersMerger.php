<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use Illuminate\Support\Facades\App;
use Statamic\Entries\Entry as EntryModel;
use UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry;

/**
 * Merges classifications and identifiers tab values from a schema_objects
 * entry into the built schema node using the appropriate schema.org value
 * structures (PropertyValue, CategoryCode, standalone properties).
 */
class SchemaClassificationsIdentifiersMerger
{
    /**
     * @param  IdentifierMergerRegistry  $registry  The mergers to apply, read on each merge
     *                                              so a later registration is seen.
     */
    public function __construct(private readonly IdentifierMergerRegistry $registry) {}

    /**
     * Merge classifications/identifiers tab values into the schema node.
     *
     * For each merger, all non-empty values from the entry's replicator field
     * are used to build fragments (scalar properties + optional PropertyValue).
     * Fragments are merged; multiple values for the same property become
     * arrays; all identifier PropertyValues are combined with any existing
     * node identifier.
     *
     * @param  array<string, mixed>  $node  Built node from schema.type + schema.properties
     * @return array<string, mixed> Node with classifications/identifiers merged
     */
    public function merge(EntryModel $entry, array $node): array
    {
        $identifierValues = $this->collectExistingIdentifierValues($node);
        unset($node['identifier']);

        // Derive base URL from node @id (same logic as SchemaOutputService: strip fragment)
        $baseUrl = $this->baseUrlFromNodeId($node['@id'] ?? null);

        foreach ($this->registry->all() as $merger) {
            $values = $this->getAllReplicatorValues($entry, $merger->sourceKey());
            if ($values === []) {
                continue;
            }

            $sourceKey = $merger->sourceKey();

            // Add scalar properties (each value; multiple become arrays)
            foreach ($values as $value) {
                $fragment = $merger->buildFragment($value);
                foreach ($fragment as $key => $fragmentValue) {
                    if ($key === 'identifier') {
                        continue;
                    }

                    $node = $this->addScalarToNode($node, $key, $fragmentValue);
                }
            }

            // One PropertyValue per replicator field; value is string or array of strings
            $firstFragment = $merger->buildFragment($values[0]);
            $propertyValue = $firstFragment['identifier'] ?? null;
            if (\is_array($propertyValue) && isset($propertyValue['@type'])) {
                $propertyValue['value'] = \count($values) === 1 ? $values[0] : $values;
                $rawEntryId = $entry->id();
                $entryId = \is_scalar($rawEntryId) ? (string) $rawEntryId : '';
                $propertyValue['@id'] = $this->buildPropertyValueId(
                    $baseUrl,
                    $entryId !== '' ? $entryId : 'unknown',
                    $sourceKey
                );
                $identifierValues[] = $propertyValue;
            }
        }

        if ($identifierValues !== []) {
            $node['identifier'] = \count($identifierValues) === 1
                ? $identifierValues[0]
                : $identifierValues;
        }

        unset(
            $baseUrl,
            $firstFragment,
            $fragment,
            $fragmentValue,
            $identifierValues,
            $key,
            $merger,
            $propertyValue,
            $rawEntryId,
            $sourceKey,
            $value,
            $values
        );

        return $node;
    }

    /**
     * Derive base URL from node @id (strip fragment after #), matching SchemaOutputService.
     *
     * @param  mixed  $nodeId  Node @id (e.g. "https://example.test/#uuid" or "#uuid")
     * @return string Base URL before "#", or empty string if fragment-only
     */
    protected function baseUrlFromNodeId(mixed $nodeId): string
    {
        // A null or empty @id needs no check of its own: null fails is_string(), and ''
        // has no '#', so both end at the empty string below.
        if (! \is_string($nodeId)) {
            return '';
        }

        if (str_contains($nodeId, '#')) {
            // The check above guarantees the position is an int, and the cast only narrows strpos()'s int|false for the analyzer
            // @pest-mutate-ignore: RemoveIntegerCast
            return substr($nodeId, 0, (int) strpos($nodeId, '#'));
        }

        return '';
    }

    /**
     * Build @id for a PropertyValue: baseUrl#entryId-sourceKey (or fragment-only).
     *
     * @param  string  $baseUrl  Base URL (empty for fragment-only @id)
     * @param  string  $entryId  Schema object entry id
     * @param  string  $sourceKey  Field handle (e.g. "duns", "naics")
     * @return string Full @id or fragment (e.g. "https://example.test/#uuid-duns" or "#uuid-duns")
     */
    protected function buildPropertyValueId(
        string $baseUrl,
        string $entryId,
        string $sourceKey
    ): string {
        $fragment = $entryId.'-'.$sourceKey;

        // A stand-in for the empty base URL gives the same fragment-only id, so no test can tell them apart
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return $baseUrl !== '' ? $baseUrl.'#'.$fragment : '#'.$fragment;
    }

    /**
     * Add a scalar (or list) value to the node, accumulating multiple values as array.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    protected function addScalarToNode(array $node, string $key, mixed $scalarValue): array
    {
        if (! \array_key_exists($key, $node)) {
            $node[$key] = $scalarValue;

            return $node;
        }

        $existing = $node[$key];
        $node[$key] = \is_array($existing) && array_is_list($existing)
            ? array_merge($existing, [$scalarValue])
            : [$existing, $scalarValue];
        unset($existing);

        return $node;
    }

    /**
     * Get all non-empty values from a replicator field on the entry (enabled rows only).
     *
     * @return array<int, string>
     */
    protected function getAllReplicatorValues(EntryModel $entry, string $key): array
    {
        $rows = $entry->get($key);

        if (! \is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! \is_array($row)) {
                continue;
            }

            $enabled = $row['enabled'] ?? true;
            if ($enabled === false) {
                continue;
            }

            if (($row['type'] ?? null) === 'antlers') {
                /** @var array<string, mixed> $antlersRow */
                $antlersRow = $row;
                /** @var string|null $parsed */
                $parsed = App::make(SchemaOutputService::class)
                    ->resolveIdentifiersTabAntlersRow($antlersRow, $entry);
                if ($parsed !== null && $parsed !== '') {
                    $out[] = $parsed;
                }

                continue;
            }

            $val = $row['value'] ?? null;
            if ($val === null) {
                continue;
            }

            if ($val === '') {
                continue;
            }

            if (\is_scalar($val)) {
                $out[] = (string) $val;
            }
        }

        unset($antlersRow, $enabled, $row, $rows, $val);

        return $out;
    }

    /**
     * Normalize node identifier to a list of identifier items (PropertyValue or string).
     *
     * @param  array<string, mixed>  $node
     * @return array<int, array<string, mixed>|string>
     */
    protected function collectExistingIdentifierValues(array $node): array
    {
        $existing = $node['identifier'] ?? null;

        if ($existing === null || $existing === '') {
            unset($existing);

            return [];
        }

        if (\is_array($existing) && ! isset($existing['@type']) && array_is_list($existing)) {
            /** @var array<int, array<string, mixed>|string> $out */
            $out = array_values(
                array_filter(
                    $existing,
                    fn ($item): bool => $item !== null && $item !== ''
                )
            );
            unset($existing);

            return $out;
        }

        if (\is_array($existing) && isset($existing['@type'])) {
            /** @var array<string, mixed> $existing */
            return [$existing];
        }

        if (\is_scalar($existing)) {
            $out = [(string) $existing];
            unset($existing);

            return $out;
        }

        unset($existing);

        return [];
    }
}
