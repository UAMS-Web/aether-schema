<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Illuminate\Support\Collection;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\Compare;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Query\Builder;
use UAMSWeb\Aether\Schema\Support\RequestAttributeMemo;

/**
 * Hydrates the entries a context entity references through `entries` fields, running each
 * field query once per request.
 */
class EntriesFieldHydrator
{
    /**
     * Request memo: `entries` field handles on a context entity's blueprint, keyed by
     * {@see antlersEntityContextCacheKey()} (the walk repeats for every Antlers
     * replicator row on the same subject entry).
     */
    private const string REQUEST_ENTRIES_FIELD_HANDLES_CACHE = '_app_schema_output_entries_field_handles';

    /**
     * Request memo: the entries an `entries` field's query builder resolves to,
     * keyed by the builder's pinned identity, so every snippet that loops one field
     * on one entity runs its query once.
     */
    private const string REQUEST_ENTRIES_FIELD_HYDRATION_MEMO = '_app_schema_output_entries_field_hydration_memo';

    public function __construct(
        private readonly ObjectIdentityKeys $identityKeys,
        private readonly AntlersTemplateReferences $templateReferences,
    ) {}

    /**
     * Replace the query builder of each referenced `entries` field with its entries.
     *
     * Augmentation leaves an `entries` field without `max_items: 1` as a query
     * builder, and an Antlers pair over a builder in this pipeline iterates zero
     * times. The `terms` equivalent is
     * {@see hydrateTermsLikeFieldValuesForSchemaAntlersContext()}.
     *
     * Only fields the snippet names are loaded, and there is no fallback to every
     * field when it names none: an `entries` field can hold many entries, and
     * loading ones nothing reads has a measurable cost. A value that is not a
     * builder is left alone, so a `max_items: 1` field keeps its single entry for
     * `{{ field:title }}`.
     *
     * @param  EntryContract|Term|null  $contextEntity  Entity whose blueprint names the fields
     * @param  array<string, mixed>  $context  Antlers context for this snippet
     * @param  string  $template  The Antlers snippet about to be parsed
     * @return array<string, mixed> Context with referenced entries fields loaded
     */
    public function hydrateReferencedEntriesFieldsForSchemaAntlersContext(
        EntryContract|Term|null $contextEntity,
        array $context,
        string $template
    ): array {
        // Skip a context without an entity, whose blueprint names no fields
        if ($contextEntity === null) {
            return $context;
        }

        $entriesHandles = $this->collectEntriesFieldHandles($contextEntity);

        // Skip an entity whose blueprint has no entries field, before scanning the
        // template; the loop below would change nothing either
        if ($entriesHandles === []) {
            // Without the return the loop below runs over no handles and returns the same context, so only an unobserved template scan is saved
            // @pest-mutate-ignore: RemoveEarlyReturn
            return $context;
        }

        $referenced = $this->templateReferences->antlersTemplateReferencedIdentifierSet($template);

        foreach ($entriesHandles as $handle) {
            $present = $context[$handle] ?? null;

            // Skip a field the snippet does not name, or one that is not a builder
            if (
                ! isset($referenced[$handle])
                || ! Compare::isQueryBuilder($present)
            ) {
                unset(
                    $handle,
                    $present
                );

                continue;
            }

            /** @var Builder $present */
            // Run the field's query once per builder for the request
            $entries = RequestAttributeMemo::remember(
                self::REQUEST_ENTRIES_FIELD_HYDRATION_MEMO,
                $this->identityKeys->pinnedObjectIdentityKey($present),
                static fn (): mixed => $present->get()
            );

            // Keep the builder when its query did not return a collection
            if (! $entries instanceof Collection) {
                unset(
                    $entries,
                    $handle,
                    $present
                );

                continue;
            }

            $context[$handle] = $entries;

            unset(
                $entries,
                $handle,
                $present
            );
        }

        unset(
            $entriesHandles,
            $referenced
        );

        return $context;
    }

    /**
     * Handles of the top-level `entries` fields on an entity's blueprint.
     *
     * @param  EntryContract|Term  $contextEntity  Entity whose blueprint is read
     * @return list<string> The handles, empty when the entity has no blueprint
     */
    private function collectEntriesFieldHandles(
        EntryContract|Term $contextEntity
    ): array {
        /** @var list<string> $handles */
        $handles = RequestAttributeMemo::remember(
            self::REQUEST_ENTRIES_FIELD_HANDLES_CACHE,
            $this->identityKeys->antlersEntityContextCacheKey($contextEntity),
            function () use ($contextEntity): array {
                // Skip an entity that exposes no blueprint (partial test doubles)
                if (! method_exists($contextEntity, 'blueprint')) {
                    return [];
                }

                $blueprint = $contextEntity->blueprint();

                // Skip an entity whose blueprint is missing
                if (! $blueprint instanceof Blueprint) {
                    return [];
                }

                /** @var list<string> $entriesHandles */
                $entriesHandles = [];

                foreach ($blueprint->fields()->all() as $field) {
                    /** @var Field $field */
                    // Keep the handle of every top-level entries field
                    // Field type handles are not numeric strings, so a loose comparison equals the strict one
                    // @pest-mutate-ignore: TrueToFalse
                    if (\in_array($field->type(), ['entries', 'schema_template_entries'], true)) {
                        $entriesHandles[] = $field->handle();
                    }

                    unset($field);
                }

                return $entriesHandles;
            }
        );

        return $handles;
    }
}
