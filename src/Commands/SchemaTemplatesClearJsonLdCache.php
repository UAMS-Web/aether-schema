<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Commands;

use Illuminate\Console\Command;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

/**
 * Artisan command that clears the schema JSON-LD output cache, last-good copies
 * included.
 *
 * Matches the Statamic control panel **Clear** action so operators can invalidate
 * cached JSON-LD script payloads from CI or a shell without opening the CP.
 */
class SchemaTemplatesClearJsonLdCache extends Command
{
    /** @var string */
    protected $signature = 'schema-templates:clear-json-ld-cache';

    /** @var string */
    protected $description = 'Clear the schema JSON-LD output cache, previous copies included (same as CP Clear)';

    /**
     * Rotate the bust generation and the clear epoch so every page composes its
     * JSON-LD fresh on its next request.
     *
     * @return int Laravel `Command::SUCCESS` after the clear completes
     */
    public function handle(): int
    {
        // Resolve the cache helper from the container
        $cache = app(SchemaJsonLdOutputCache::class);

        // Rotate the bust generation and the clear epoch, and persist last bump metadata
        $cache->clear();

        // Report success for operators and automation logs
        $this->info('Schema JSON-LD cache cleared, previous copies included.');

        // Unset local variables to free up memory
        unset(
            $cache
        );

        // Return success
        return self::SUCCESS;
    }
}
