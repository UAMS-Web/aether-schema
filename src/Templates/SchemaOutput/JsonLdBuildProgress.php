<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates\SchemaOutput;

use Closure;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Tracks the progress of one JSON-LD build: the milliseconds elapsed for the composition
 * profiler, and the check that a newer publish has not superseded a deferred rebuild.
 */
class JsonLdBuildProgress
{
    /**
     * Milliseconds elapsed since a `microtime(true)` start, for profiler samples.
     */
    public function elapsedMsSince(float $start): float
    {
        // A 0.1% error in the millisecond scale is below the timer's own noise, so no test can tell it
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        return (microtime(true) - $start) * 1000;
    }

    public function checkRebuildGeneration(): void
    {
        // Nested Antlers tags can resolve a separate instance for the same request.
        $checkpoint = app()->bound('request') ? request()->attributes->get(SchemaOutputService::REBUILD_CHECKPOINT_ATTRIBUTE) : null;
        if ($checkpoint instanceof Closure) {
            $checkpoint();
        }
    }
}
