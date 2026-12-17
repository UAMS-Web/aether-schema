<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\Relationship;

use Illuminate\Support\Collection;
use Statamic\Assets\Asset;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Globals\Variables;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Records the optional per-request JSON-LD composition profile that
 * `SchemaThingFromRelationshipResolver` fills while it builds relationship nodes.
 */
final class RelationshipProfileRecorder
{
    private const string PROFILE_BAG = JsonLdCompositionProfiler::REQUEST_JSON_LD_COMPOSITION_PROFILE;

    /**
     * Record a profiling sample for a target-collection pass.
     *
     * @param  string  $mode  Traversal mode.
     * @param  array<int, mixed>  $targets  Collected target entities.
     * @param  float  $start  Collection start timestamp.
     */
    public function recordProfileCollectorSample(
        string $mode,
        array $targets,
        float $start
    ): void {
        if (! app()->bound('request')) {
            return;
        }

        // A scale of 999 or 1001 is not distinguishable from 1000 in an elapsed time.
        // @pest-mutate-ignore: IncrementInteger, DecrementInteger
        $elapsedMs = (microtime(true) - $start) * 1000;

        $callsKey = 'relationship_collect_'.$mode.'_calls';
        $msKey = 'relationship_collect_'.$mode.'_ms';
        $countKey = 'relationship_targets_'.$mode;

        $this->recordProfileIncrement($callsKey, 1);
        $this->recordProfileAddMs($msKey, $elapsedMs);
        $this->recordProfileIncrement($countKey, \count($targets));
    }

    /**
     * Record a profiling sample for a full canonical build.
     *
     * @param  string  $mode  Traversal mode.
     * @param  string  $schemaObject  Schema object type.
     * @param  mixed  $targetEntity  Resolved relationship target.
     * @param  array<string, mixed>  $context  Antlers context.
     * @param  float  $start  Build start timestamp.
     */
    public function recordProfileFullBuildSample(
        string $mode,
        string $schemaObject,
        mixed $targetEntity,
        array $context,
        float $start
    ): void {
        if (! app()->bound('request')) {
            return;
        }

        // A scale of 999 or 1001 is not distinguishable from 1000 in an elapsed time.
        // @pest-mutate-ignore: IncrementInteger, DecrementInteger
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->recordProfileIncrement('relationship_full_build_calls', 1);
        $this->recordProfileAddMs('relationship_full_build_ms', $elapsedMs);

        $topLimitConfig = config('schema_templates.json_ld_compose_profile.top_n', 10);
        $topLimit = max(
            1,
            (int) (\is_scalar($topLimitConfig) ? $topLimitConfig : 10)
        );

        $tplEntryIdRaw = $context[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_ENTRY_ID] ?? null;
        $propKeyRaw = $context[SchemaOutputService::ANTLERS_SCHEMA_PROPERTY_KEY] ?? null;

        $sample = [
            'ms' => round($elapsedMs, 2),
            'mode' => $mode,
            'schema_object' => $schemaObject,
            'target_entity_type' => $this->profileEntityType($targetEntity),
            'target_id' => $this->profileEntityId($targetEntity),
            'caller_template_entry_id' => \is_string($tplEntryIdRaw) ? $tplEntryIdRaw : null,
            'caller_property_key' => \is_string($propKeyRaw) ? $propKeyRaw : null,
        ];

        $bag = $this->profileBag();

        $top = $bag['relationship_full_build_top'] ?? [];
        if (! \is_array($top)) {
            $top = [];
        }

        $top[] = $sample;

        /** @var list<array<string, mixed>> $top */
        // Read a sample's milliseconds, with a missing or non-numeric timing as zero
        $sampleMs = static function (array $sample): float {
            $msRaw = $sample['ms'] ?? null;

            // <=> compares a numeric string numerically, so the cast changes no order.
            // @pest-mutate-ignore: RemoveDoubleCast
            return \is_numeric($msRaw) ? (float) $msRaw : 0.0;
        };

        usort($top, static fn (array $a, array $b): int => $sampleMs($b) <=> $sampleMs($a));

        // Slicing a list that already holds exactly the limit leaves it unchanged.
        // @pest-mutate-ignore: GreaterToGreaterOrEqual
        if (\count($top) > $topLimit) {
            $top = \array_slice($top, 0, $topLimit);
        }

        $bag['relationship_full_build_top'] = $top;

        request()->attributes->set(self::PROFILE_BAG, $bag);
    }

    /**
     * The request's composition profile bag, or an empty bag before the first write.
     *
     * @return array<mixed>
     */
    private function profileBag(): array
    {
        $bag = request()->attributes->get(self::PROFILE_BAG);

        return \is_array($bag) ? $bag : [];
    }

    public function recordProfileIncrement(string $key, int $delta): void
    {
        $bag = $this->profileBag();

        $currentCount = $bag[$key] ?? 0;
        $bag[$key] = (int) (\is_scalar($currentCount) ? $currentCount : 0) + $delta;

        request()->attributes->set(self::PROFILE_BAG, $bag);
    }

    public function recordProfileAddMs(string $key, float $elapsedMs): void
    {
        $bag = $this->profileBag();

        $currentMs = $bag[$key] ?? 0.0;
        $bag[$key] = (float) (\is_scalar($currentMs) ? $currentMs : 0.0) + $elapsedMs;

        request()->attributes->set(self::PROFILE_BAG, $bag);
    }

    private function profileEntityType(mixed $entity): string
    {
        if ($entity instanceof EntryContract) {
            return 'entry';
        }

        if ($entity instanceof TermContract) {
            return 'term';
        }

        if ($entity instanceof Asset) {
            return 'asset';
        }

        if ($entity instanceof Variables) {
            return 'global';
        }

        return 'unknown';
    }

    private function profileEntityId(mixed $entity): string
    {
        if (
            \is_object($entity)
            && \str_starts_with(
                $entity::class,
                'Mockery_'
            )
        ) {
            return '';
        }

        if ($entity instanceof EntryModel) {
            $entryId = $entity->id();

            return \is_scalar($entryId) ? (string) $entryId : '';
        }

        if ($entity instanceof TaxonomyTerm) {
            $termId = $entity->id();

            // A term id is always a non-empty string (taxonomy::slug), so neither the cast nor
            // the fallback is reached.
            // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
            return \is_scalar($termId) ? (string) $termId : '';
        }

        if ($entity instanceof LocalizedTerm) {
            $localizedTerm = $entity->term();
            $localizedTermId = $localizedTerm instanceof TaxonomyTerm ? $localizedTerm->id() : null;

            // A term id is always a string, so the cast changes nothing.
            // @pest-mutate-ignore: RemoveStringCast
            return \is_scalar($localizedTermId) ? (string) $localizedTermId : '';
        }

        if ($entity instanceof Asset) {
            $assetPath = $entity->path();

            // An asset path is always a string, so the cast changes nothing.
            // @pest-mutate-ignore: RemoveStringCast
            return \is_scalar($assetPath) ? (string) $assetPath : '';
        }

        if ($entity instanceof Variables) {
            $variablesHandle = $entity->handle();

            // A global set handle is always a string, so the cast changes nothing.
            // @pest-mutate-ignore: RemoveStringCast
            return \is_scalar($variablesHandle) ? (string) $variablesHandle : '';
        }

        return '';
    }
}
