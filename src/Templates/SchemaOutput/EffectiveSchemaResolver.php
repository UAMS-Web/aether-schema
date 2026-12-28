<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Statamic\Entries\Entry;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Value;
use Statamic\Structures\Page;
use UAMSWeb\Aether\Enums\SchemaType;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;
use UAMSWeb\Aether\Schema\Templates\SchemaPropertyValidator;

/**
 * Resolves the effective schema of a schema object entry: its own type and properties plus
 * those inherited from parent entries, and the type override rules.
 */
class EffectiveSchemaResolver
{
    /**
     * Resolve effective schema (type + properties) for an entry with parent
     * inheritance.
     *
     * When the entry has a parent in the collection's structure (tree), any type or
     * property not set on the entry is inherited from the parent (recursively).
     * Properties taken from a parent or from "inherit_from" are limited to names
     * valid for this entry's effective Schema.org type (union when type is an
     * array). Additional entries in "inherit_from" contribute properties only
     * (after the parent). Cycles are detected via $visitedIds and broken by not
     * merging.
     * No root entry is required; any entry may have zero or one structure parent.
     *
     * @param  array<int, string>  $visitedIds  Entry ids already visited (cycle detection)
     * @return array{type: mixed, properties: array<string, mixed>}|null Effective schema or null if invalid
     */
    public function getEffectiveSchema(EntryModel $entry, array $visitedIds = []): ?array
    {
        // A compose resolves the same entry, and each ancestor above it, once per
        // property that reads them. The result depends only on the entry and the
        // chain already walked, so both are the key (each localization has its own id).
        $rawId = $entry->id();

        // An entry with no id has nothing to tell it from another, so it is never memoized
        if (! \is_scalar($rawId) || (string) $rawId === '') {
            return $this->resolveEffectiveSchema($entry, $visitedIds);
        }

        $memoKey = (string) $rawId.'|'.implode(',', $visitedIds);
        $effective = RenderScopedMemo::remember(
            'effective_schema',
            $memoKey,
            fn (): ?array => $this->resolveEffectiveSchema($entry, $visitedIds)
        );

        return \is_array($effective) ? $effective : null;
    }

    /**
     * Resolve the effective schema without memoization.
     *
     * @param  array<int, string>  $visitedIds  Entry ids already visited (cycle detection)
     * @return array{type: mixed, properties: array<string, mixed>}|null
     */
    private function resolveEffectiveSchema(EntryModel $entry, array $visitedIds): ?array
    {
        $rawEntryId = $entry->id();
        $entryId = \is_scalar($rawEntryId) ? (string) $rawEntryId : '';
        $entrySchema = $entry->get('schema');
        $entryType = \is_array($entrySchema) && isset($entrySchema['type']) ? $entrySchema['type'] : null;
        /** @var array<string, mixed> $entryProperties */
        $entryProperties = \is_array($entrySchema) && isset($entrySchema['properties']) && \is_array($entrySchema['properties'])
            ? $entrySchema['properties']
            : [];

        // Break cycle: do not follow parent if this entry was already visited
        if (\in_array($entryId, $visitedIds, true)) {
            if (! $this->isTypeSet($entryType)) {
                return null;
            }

            return [
                'type' => $entryType,
                'properties' => $entryProperties,
            ];
        }

        $visited = array_merge($visitedIds, [$entryId]);
        $parentId = $this->getStructureParentId($entry);

        if ($parentId === null || $parentId === '') {
            $effectiveType = $entryType;
            $effectiveProperties = $entryProperties;
        } else {
            $parentEntry = EntryFacade::find($parentId);
            if (! $parentEntry instanceof EntryModel) {
                $effectiveType = $entryType;
                $effectiveProperties = $entryProperties;
            } else {
                $parentEffective = $this->getEffectiveSchema($parentEntry, $visited);
                $parentType = $parentEffective['type'] ?? null;
                $parentProperties = \is_array($parentEffective['properties'] ?? null)
                    ? $parentEffective['properties']
                    : [];

                $effectiveType = $this->isTypeSet($entryType) ? $entryType : $parentType;

                // Filter parent properties to allowed names for the entry's effective type
                $effectiveProperties = $this->filterInheritedPropertiesForRecipientType(
                    $parentProperties,
                    $effectiveType
                );

                foreach ($entryProperties as $key => $value) {
                    // ---
                    // Check if the value is an array and a group-like value and the mode is
                    // inherit_custom
                    // ---
                    if (
                        $this->isPropertyGroupValue($value)
                        && $value['mode'] === 'inherit_custom'
                    ) {
                        // Set the value to the effective properties array
                        $effectiveProperties[$key] = [
                            'mode' => 'inherit_custom',
                            'value' => \is_array($value['value'] ?? null) ? $value['value'] : [],
                            '_inherit_base' => $effectiveProperties[$key] ?? null,
                        ];
                    } elseif ($this->isValueSetAndNonEmpty($value)) { // Check if the value is set and non-empty
                        // Set the value to the effective properties array
                        $effectiveProperties[$key] = $value;
                    }
                }

                // Unset local variables to free up memory
                unset(
                    $parentEffective,
                    $parentEntry,
                    $parentProperties,
                    $parentType
                );
            }

            // Unset local variables to free up memory
            unset(
                $parentId
            );
        }

        if (! $this->isTypeSet($effectiveType)) {
            return null;
        }

        // ---
        // Merge properties from additional "inherit_from" entries (order: earlier
        // overridden by later)
        // ---
        $inheritFromIds = $this->normalizeInheritFromIds($entry->get('inherit_from'));
        foreach ($inheritFromIds as $otherId) {
            if (\in_array($otherId, $visited, true)) {
                continue;
            }

            $visited[] = $otherId;
            $otherEntry = EntryFacade::find($otherId);
            if (! $otherEntry instanceof EntryModel) {
                // Unset local variables to free up memory
                unset(
                    $otherEntry
                );

                continue;
            }

            $otherEffective = $this->getEffectiveSchema($otherEntry, $visited);
            if (! \is_array($otherEffective['properties'] ?? null)) {
                // Unset local variables to free up memory
                unset(
                    $otherEffective,
                    $otherEntry
                );

                continue;
            }

            // Restrict inherit_from properties to names valid for this recipient type
            $otherPropertiesFiltered = $this->filterInheritedPropertiesForRecipientType(
                $otherEffective['properties'],
                $effectiveType
            );

            // Merge each filtered key when the recipient still has an empty value there
            foreach ($otherPropertiesFiltered as $key => $value) {
                if (! $this->isValueSetAndNonEmpty($effectiveProperties[$key] ?? null)) {
                    $effectiveProperties[$key] = $value;
                }
            }

            // Unset local variables to free up memory
            unset(
                $otherPropertiesFiltered,
                $otherEffective,
                $otherEntry
            );
        }

        // Unset local variables to free up memory
        unset(
            $inheritFromIds,
            $otherId,
            $visited
        );

        // Unset local variables to free up memory
        unset(
            $entryId,
            $entryProperties,
            $entrySchema,
            $entryType
        );

        return [
            'type' => $effectiveType,
            'properties' => $effectiveProperties,
        ];
    }

    /**
     * Normalize "inherit_from" field value to a list of entry ids.
     *
     * @param  mixed  $value  Entry id, array of ids, or empty
     * @return array<int, string>
     */
    protected function normalizeInheritFromIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (\is_array($value)) {
            $ids = [];
            foreach ($value as $id) {
                if (\is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }

            return array_values(array_unique($ids));
        }

        if (\is_string($value)) {
            return [$value];
        }

        return [];
    }

    /**
     * Keep only property keys valid for the recipient's Schema.org type(s) when
     * merging inherited data. Unknown types (no Spatie class) leave the array
     * unchanged so legacy content is not stripped.
     *
     * @param  array<string, mixed>  $properties  Properties from parent or inherit_from
     * @param  mixed  $effectiveType  Resolved schema.type (string or list of strings)
     * @return array<string, mixed> Filtered properties
     */
    protected function filterInheritedPropertiesForRecipientType(
        array $properties,
        mixed $effectiveType
    ): array {
        // Normalize effective schema.type to a list of Schema.org type name strings
        $typeNames = $this->normalizeEffectiveSchemaTypeToStringList($effectiveType);

        // Collect the property names permitted for those types
        $allowedNames = [];

        // Walk each Schema.org type name declared on the recipient
        foreach ($typeNames as $typeName) {
            // Walk each property exposed by the Spatie type class for that name
            foreach (SchemaPropertyValidator::validPropertiesForType($typeName) as $propertyName) {
                // Record the property as inheritable for this recipient
                $allowedNames[] = $propertyName;
            }
        }

        // Check whether the recipient has no type, or only types unknown to Spatie,
        // so the allowlist is empty
        if ($allowedNames === []) {
            // Return the inherited map unchanged when no vocabulary was resolved
            return $properties;
        }

        $allowedKeys = array_flip($allowedNames);

        // Build the output map with only keys that pass the allowlist
        $filtered = [];

        // Walk each key and value proposed from a parent or inherit_from source
        foreach ($properties as $key => $value) {
            // Check if this property name is valid for the recipient type(s)
            if (isset($allowedKeys[$key])) {
                // Copy the inherited value under an allowed key
                $filtered[$key] = $value;
            }
        }

        // Unset local variables to free up memory
        unset(
            $allowedKeys,
            $allowedNames,
            $key,
            $propertyName,
            $typeName,
            $typeNames,
            $value
        );

        // Return only inherited keys that belong to the recipient vocabulary
        return $filtered;
    }

    /**
     * Normalize schema.type to a deduplicated list of non-empty strings.
     *
     * @param  mixed  $type  String, list of strings, or other (yields empty list)
     * @return list<string> Unique non-empty type name strings in first-seen order
     */
    public function normalizeEffectiveSchemaTypeToStringList(
        mixed $type
    ): array {
        // Check if schema.type is a single non-empty string
        if (
            \is_string($type)
            && $type !== ''
        ) {
            // Return that value as the sole segment
            return [$type];
        }

        // Check if schema.type is not an array of type segments
        if (! \is_array($type)) {
            // Return empty when the stored type is not a string or list
            return [];
        }

        // Collect each non-empty string segment from the type list
        $names = [];

        // Walk each raw item stored in the schema.type array
        foreach ($type as $item) {
            // Check if the item is a usable non-empty type name string
            if (
                \is_string($item)
                && $item !== ''
            ) {
                // Append the segment for later deduplication
                $names[] = $item;
            }
        }

        // Deduplicate segments while keeping array_values order stable
        $unique = array_values(array_unique($names));

        // Unset local variables to free up memory
        unset(
            $item,
            $names
        );

        // Return the normalized list of Schema.org type names
        return $unique;
    }

    /**
     * Normalize `type_override` values supplied via Antlers context to type name
     * strings.
     *
     * @param  mixed  $raw  List-like array from the tag; other shapes yield []
     * @return list<string> Unique non-empty trimmed strings in first-seen order
     */
    public function normalizeTypeOverrideContextList(mixed $raw): array
    {
        if (! \is_array($raw) || $raw === []) {
            return [];
        }

        $names = [];

        foreach ($raw as $item) {
            if ($item instanceof Value) {
                $item = $item->value();
            }

            if (
                \is_string($item)
                || \is_int($item)
                || \is_float($item)
            ) {
                $t = trim((string) $item);
                if ($t !== '') {
                    $names[] = $t;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether at least one override type is compatible with at least one entry
     * effective type.
     *
     * Compatible when {@code $O === $E} or when {@code $O} resolves in
     * {@see SchemaType} and {@code $E} appears in {@see SchemaType::ancestorsOf($O)}
     * (i.e., {@code $O} is a subtype of {@code $E} in the shipped enum graph).
     * Unknown override types only match by exact string equality to an entry type.
     *
     * @param  list<string>  $overrideTypeNames  Normalized override list (non-empty)
     * @param  list<string>  $entryTypeNames  Normalized effective entry types (non-empty)
     */
    public function typeOverrideListIsCompatibleWithEntryTypes(
        array $overrideTypeNames,
        array $entryTypeNames
    ): bool {
        foreach ($overrideTypeNames as $o) {
            foreach ($entryTypeNames as $e) {
                if ($o === $e) {
                    return true;
                }

                if (SchemaType::tryFrom($o) === null) {
                    continue;
                }

                // Type names are enum names, never numeric strings, so a loose comparison equals the strict one
                // @pest-mutate-ignore: TrueToFalse
                $isAncestor = \in_array($e, SchemaType::ancestorsOf($o), true);

                if ($isAncestor) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the parent entry id from the collection structure (tree), or null.
     *
     * Used for schema property inheritance: the structure defines the hierarchy,
     * not a parent field on the entry.
     *
     * @return string|null Parent entry id, or null if no structure or no parent
     */
    protected function getStructureParentId(EntryModel $entry): ?string
    {
        if (! $entry->hasStructure()) {
            return null;
        }

        $page = $entry->page();
        if (! $page instanceof Page) {
            return null;
        }

        $parentPage = $page->parent();
        if (! $parentPage instanceof Page || $parentPage->isRoot()) {
            return null;
        }

        $parentId = $parentPage->id();

        // Unset local variables to free up memory
        unset(
            $page,
            $parentPage
        );

        // The caller treats an empty parent id as none
        return \is_string($parentId) ? $parentId : null;
    }

    /**
     * Whether the schema type is set and non-empty (string or non-empty array).
     */
    protected function isTypeSet(mixed $type): bool
    {
        if ($type === null || $type === '') {
            return false;
        }

        if (\is_array($type)) {
            return array_filter($type, fn ($t): bool => $t !== null && $t !== '') !== [];
        }

        return true;
    }

    /**
     * Whether a raw property value is set and non-empty for inheritance purposes.
     *
     * For group-like values (mode + value): "set" when mode is disable,
     * inherit_custom, or custom with non-empty value; plain inherit with no
     * custom value is not set.
     */
    protected function isValueSetAndNonEmpty(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (\is_array($value)) {
            if ($this->isPropertyGroupValue($value)) {
                $mode = $value['mode'] ?? 'inherit';

                // Check if the mode is disable
                if ($mode === 'disable') {
                    // Return true to signal the value is set and non-empty
                    return true;
                }

                // Check if the mode is inherit_custom
                if ($mode === 'inherit_custom') {
                    // Return true to signal the value is set and non-empty
                    return true;
                }

                if ($mode === 'custom') {
                    return $this->propertyValueRowsNonEmpty($value['value'] ?? null);
                }

                return false;
            }

            // @phpstan-ignore notIdentical.alwaysTrue (the earlier null/''/property-group guards leave $value narrowed to a non-empty array here; the explicit non-empty check keeps the "set and non-empty" intent readable)
            return $value !== [];
        }

        return true;
    }

    /**
     * Whether the value is group-like (has "mode" key for inherit/disable/custom).
     *
     * @param  mixed  $value  Raw property value
     *
     * @phpstan-assert-if-true array<string, mixed>  $value
     */
    public function isPropertyGroupValue(mixed $value): bool
    {
        return \is_array($value)
            && \array_key_exists('mode', $value);
    }

    /**
     * Whether replicator rows or legacy string are non-empty (for group custom value).
     *
     * @param  mixed  $value  value subfield (array of rows or string)
     */
    protected function propertyValueRowsNonEmpty(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (\is_array($value)) {
            return $value !== [];
        }

        return true;
    }
}
