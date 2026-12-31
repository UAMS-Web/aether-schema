<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use Closure;
use Illuminate\Support\Facades\Cache;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Site;
use Statamic\Taxonomies\LocalizedTerm;

use function Illuminate\Support\defer;

/**
 * Service for generation-scoped JSON-LD output cache keys and CP-facing metadata.
 *
 * Maintains a monotonic bust counter so
 * `SchemaOutputService::outputForCurrentContext` keys rotate without scanning the
 * cache store; also stores last bump and warm summaries for the control panel.
 */
final class SchemaJsonLdOutputCache
{
    /**
     * Request attribute set when a page renders without current JSON-LD.
     */
    public const string INCOMPLETE_ATTRIBUTE = 'schema_templates.json_ld_incomplete';

    public const string DEFERRED_CACHE_KEY_ATTRIBUTE = 'schema_templates.deferred_cache_key';

    // A nanosecond more or less moves the interval by nothing a clock can show a test
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    private const int REBUILD_CHECK_INTERVAL_NS = 75_000_000;

    /**
     * Read the current bust generation from cache (defaults to zero when unset).
     *
     * @return int Non-negative integer generation used in cache key material
     */
    public function currentBust(): int
    {
        // Resolve the cache key name for the bust counter
        $key = $this->stringConfig('schema_templates.json_ld_cache.bust_cache_key');

        // Read the stored bust value (null when unset)
        $stored = Cache::get($key);

        // Coerce it to a non-negative integer, zero when unset or not numeric
        return \is_numeric($stored) ? max(0, (int) $stored) : 0;
    }

    /**
     * Increment the bust counter and record last-bump metadata for the CP utility.
     */
    public function bump(): void
    {
        // Resolve cache keys for the bust counter and last bump metadata
        $key = $this->stringConfig('schema_templates.json_ld_cache.bust_cache_key');
        $metaKey = $this->stringConfig('schema_templates.json_ld_cache.last_bump_meta_key');

        // Compute the next bust generation from the current value
        $next = $this->currentBust() + 1;

        // Persist the incremented bust counter
        Cache::forever(
            $key,
            $next
        );

        // Record when the bust happened for the control panel utility
        Cache::forever(
            $metaKey,
            [
                'bust' => $next,
                'at' => now()->toIso8601String(),
            ]
        );

        unset(
            $key,
            $metaKey,
            $next
        );
    }

    /**
     * Read last bump metadata for the control panel, or null when never bumped or
     * invalid.
     *
     * @return array{bust: int, at: string}|null Associative row with bust and ISO-8601 `at`, or null when cache is empty or
     *                                           malformed
     */
    public function lastBumpMeta(): ?array
    {
        // Resolve the cache key for last bump metadata
        $metaKey = $this->stringConfig('schema_templates.json_ld_cache.last_bump_meta_key');

        // Read the raw metadata payload from cache
        $raw = Cache::get($metaKey);

        // Check if the cached value is a usable array container. isset() below
        if (! \is_array($raw)) {
            // isset() below answers false for any value that is not an array, so dropping this return changes nothing
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        // Check if required bust and timestamp keys are present
        if (! isset($raw['bust'], $raw['at'])) {
            return null;
        }

        // Read the raw bust and timestamp values for normalization
        $bust = $raw['bust'];
        $at = $raw['at'];

        // Return a normalized associative row for callers
        return [
            'bust' => \is_scalar($bust) ? (int) $bust : 0,
            'at' => \is_scalar($at) ? (string) $at : '',
        ];
    }

    /**
     * Persist the most recent warm-run summary blob for display in the CP utility.
     *
     * @param  array<string, mixed>  $summary  Aggregated warm statistics and context fields
     */
    public function storeLastWarmSummary(
        array $summary
    ): void {
        // Store the warm summary under the configured metadata key
        Cache::forever(
            $this->stringConfig('schema_templates.json_ld_cache.last_warm_meta_key'),
            $summary
        );
    }

    /**
     * Read the last persisted warm-run summary for the control panel, or null when
     * absent.
     *
     * @return array<string, mixed>|null Decoded warm summary array, or null when unset
     */
    public function lastWarmSummary(): ?array
    {
        // Read the raw warm summary payload from cache
        $raw = Cache::get($this->stringConfig('schema_templates.json_ld_cache.last_warm_meta_key'));

        // Bail out when the payload is not an array container
        if (! \is_array($raw)) {
            return null;
        }

        // Return the cached warm summary as a string-keyed associative row
        /** @var array<string, mixed> $raw */
        return $raw;
    }

    /**
     * Serve the JSON-LD script tag cached under a key, composing it at most once
     * per key and bust generation, and not making a page request compose it
     * while an earlier payload exists.
     *
     * Each payload is written twice: under the generation-scoped key for
     * `$ttlSeconds`, and under a last-good key without the generation, kept
     * until a newer rebuild or {@see self::clear()} replaces it. A read then
     * falls into one of three cases:
     *
     * - **Current payload:** served as is.
     * - **Expired or busted, with a last-good payload:** in a web request the
     *   last-good payload is served now and the rebuild is deferred until after
     *   the response, so the first request after a content change still
     *   carries the previous JSON-LD and requests after the rebuild finishes
     *   carry the new one. The response stays out of the static page cache
     *   while it carries the previous payload. The client stops waiting
     *   at the response only where PHP can finish a request early (PHP-FPM or
     *   LiteSpeed); under other SAPIs
     *   the deferred rebuild still holds the connection open. Outside a web
     *   request (a console command such as the static site generator, or a
     *   queue job) nothing runs after a response, so the rebuild runs inline.
     * - **No payload at all** (a cleared cache, or a page never rendered): this
     *   request composes inline. A concurrent request that
     *   finds the rebuild lock held emits no JSON-LD rather than starting a
     *   second compose, and marks the request with {@see self::INCOMPLETE_ATTRIBUTE}
     *   so Statamic's static cache does not store that page.
     *
     * A deferred rebuild that throws is reported by the deferred-callback
     * runner and leaves a failure marker for `rebuild_lock_seconds`. While the
     * marker stands, reads serve the last-good payload without queueing another
     * rebuild, so a broken template costs one failed compose per period rather
     * than one per request.
     *
     * A newer publish can stop a deferred rebuild at a composition checkpoint.
     * A stopped rebuild releases its lock without writing a payload or a failure marker.
     *
     * The rebuild holds a lock per key for `rebuild_lock_seconds`, and checks the
     * key again once it holds it, so concurrent requests compose once.
     *
     * @param  string  $key  Generation-scoped key from {@see self::cacheKey()}
     * @param  int  $ttlSeconds  Lifetime of the generation-scoped payload, above zero
     * @param  Closure((Closure(): void)|null): string  $compose  Builds the script tag with an optional generation check
     * @return string The script tag, or an empty string when another request holds the rebuild and no payload exists
     */
    public function remember(
        string $key,
        int $ttlSeconds,
        Closure $compose
    ): string {
        // Serve the current payload when one is stored
        $current = Cache::get($key);

        if (\is_string($current)) {
            return $current;
        }

        // Read the last payload built for this context in any generation
        $lastGoodKey = $this->lastGoodKey($key);
        $lastGood = Cache::get($lastGoodKey);

        if (\is_string($lastGood) && $this->shouldDeferRebuild()) {
            // Queue the rebuild unless a recent one failed. The name makes a
            // second read of the same key in one request queue one rebuild, not two.
            if (Cache::get($key.':failed') === null) {
                defer(
                    fn (): ?string => $this->rebuild($key, $lastGoodKey, $ttlSeconds, $compose, true),
                    'schema-json-ld-rebuild:'.$key
                );
                $pending = request()->attributes->get(self::DEFERRED_CACHE_KEY_ATTRIBUTE);
                request()->attributes->set(
                    self::DEFERRED_CACHE_KEY_ATTRIBUTE,
                    $pending === null || $pending === $key ? $key : false,
                );
            } else {
                request()->attributes->set(self::DEFERRED_CACHE_KEY_ATTRIBUTE, false);
            }

            // Re-render the page after the deferred rebuild updates the schema cache.
            request()->attributes->set(self::INCOMPLETE_ATTRIBUTE, true);

            return $lastGood;
        }

        // Compose now, or serve the last-good payload while another request does
        $rebuilt = $this->rebuild($key, $lastGoodKey, $ttlSeconds, $compose, false);

        if ($rebuilt !== null) {
            return $rebuilt;
        }

        // Another request is rebuilding. Keep the response out of the static cache.
        request()->attributes->set(self::INCOMPLETE_ATTRIBUTE, true);
        request()->attributes->set(self::DEFERRED_CACHE_KEY_ATTRIBUTE, false);

        return \is_string($lastGood) ? $lastGood : '';
    }

    /**
     * Abandon every cached JSON-LD payload, last-good copies included, so the
     * next request for each page composes it fresh. Used by the CP **Clear**
     * action and `schema-templates:clear-json-ld-cache`; a content save calls
     * {@see self::bump()} instead, which keeps the last-good copies serving.
     */
    public function clear(): void
    {
        // Rotate the generation-scoped keys and record the bump for the CP
        $this->bump();

        // Rotate the last-good keys
        $key = $this->stringConfig('schema_templates.json_ld_cache.clear_epoch_cache_key');

        Cache::forever($key, $this->clearEpoch() + 1);
    }

    /**
     * The key under which the last payload built for a context is kept across
     * bust generations: the generation-scoped key with its `v<N>` segment
     * replaced by the current clear epoch.
     *
     * @param  string  $cacheKey  Generation-scoped key from {@see self::cacheKey()}
     * @return string The last-good key for the same site, locale, entity, slots and overrides
     */
    public function lastGoodKey(
        string $cacheKey
    ): string {
        // preg_replace() answers null only for an invalid pattern, and the pattern is fixed, so the cast only narrows the type
        // @pest-mutate-ignore: RemoveStringCast
        return (string) preg_replace(
            '/^schema_templates:json_ld:v\d+:/',
            'schema_templates:json_ld_last:e'.$this->clearEpoch().':',
            $cacheKey
        );
    }

    /**
     * Read the clear epoch, zero when unset.
     */
    private function clearEpoch(): int
    {
        $stored = Cache::get($this->stringConfig('schema_templates.json_ld_cache.clear_epoch_cache_key'));

        return \is_numeric($stored) ? max(0, (int) $stored) : 0;
    }

    /**
     * Whether a rebuild can wait until after the response: only in a web
     * request, where the HTTP kernel runs deferred callbacks once the response
     * is sent. The test runner counts as one, so tests can run them on demand.
     */
    private function shouldDeferRebuild(): bool
    {
        return ! app()->runningInConsole() || app()->runningUnitTests();
    }

    /**
     * Compose and store the payload for a key while holding its rebuild lock.
     *
     * The last-good copy is written only while the key's generation is still
     * current, so a slow rebuild for an older generation cannot replace the
     * copy a newer one already wrote.
     *
     * @param  string  $key  Generation-scoped key
     * @param  string  $lastGoodKey  Last-good key for the same context
     * @param  int  $ttlSeconds  Lifetime of the generation-scoped payload
     * @param  Closure((Closure(): void)|null): string  $compose  Builds the script tag with an optional generation check
     * @param  bool  $deferred  Whether this runs after the response, where a failure leaves a marker
     * @return string|null The payload, or null when another request holds the lock or the deferred work was superseded
     */
    private function rebuild(
        string $key,
        string $lastGoodKey,
        int $ttlSeconds,
        Closure $compose,
        bool $deferred
    ): ?string {
        // Take the rebuild lock without waiting; a holder is already composing
        $lock = Cache::lock($key.':rebuild', $this->rebuildLockSeconds());

        if (! $lock->get()) {
            return null;
        }

        try {
            // A rebuild that finished while this one waited to run needs no second compose
            $current = Cache::get($key);

            if (\is_string($current)) {
                return $current;
            }

            if ($deferred && ! $this->isCurrentGeneration($key)) {
                return null;
            }

            try {
                $composed = $compose($deferred ? $this->rebuildCheckpoint($key) : null);
            } catch (\Throwable $exception) {
                if ($deferred) {
                    if (SupersededSchemaJsonLdRebuild::isCauseOf($exception)) {
                        return null;
                    }

                    Cache::put($key.':failed', true, $this->rebuildLockSeconds());
                }

                throw $exception;
            }

            // Recheck even when composition ended before the next scheduled check.
            if ($deferred && ! $this->isCurrentGeneration($key)) {
                return null;
            }

            // Store under both keys, the last-good copy only for the current generation
            Cache::put($key, $composed, $ttlSeconds);

            if ($this->isCurrentGeneration($key)) {
                Cache::forever($lastGoodKey, $composed);
            }

            return $composed;
        } finally {
            $lock->release();
        }
    }

    private function isCurrentGeneration(string $key): bool
    {
        return str_starts_with($key, 'schema_templates:json_ld:v'.$this->currentBust().':');
    }

    /**
     * Limit file-cache reads while traversing large graphs.
     *
     * @return Closure(): void
     */
    private function rebuildCheckpoint(string $key): Closure
    {
        // The clock reading is far above any start value, so the first call checks whatever the start is
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $nextCheck = 0;

        return function () use ($key, &$nextCheck): void {
            $now = hrtime(true);
            // The clock would have to read exactly the next check time, which no test can arrange
            // @pest-mutate-ignore: SmallerToSmallerOrEqual
            if ($now < $nextCheck) {
                return;
            }

            $nextCheck = $now + self::REBUILD_CHECK_INTERVAL_NS;
            if (! $this->isCurrentGeneration($key)) {
                throw new SupersededSchemaJsonLdRebuild;
            }
        };
    }

    /**
     * How long a rebuild lock is held before it lapses, in seconds: configured,
     * else 300, and never less than one.
     */
    private function rebuildLockSeconds(): int
    {
        $configured = config('schema_templates.json_ld_cache.rebuild_lock_seconds', 300);

        return max(1, \is_numeric($configured) ? (int) $configured : 300);
    }

    /**
     * Build a deterministic cache key for the JSON-LD script tag payload in the
     * current context, or null when this context must not be cached at all.
     *
     * **Why an id-less entity must not be cached rather than key-able.** A fallback such as `spl_object_hash($contextEntity)` is a recycled memory address, not an
     * identity: PHP hands a freed object's hash straight to the next object
     * allocated, verified directly:
     *
     *     $a = new A; $h1 = spl_object_hash($a); unset($a);
     *     $b = new A; $h2 = spl_object_hash($b);   // $h1 === $h2
     *
     * so two unrelated id-less entities in one process could compute the same
     * key, and the second would be served the first's JSON-LD. A routed entry
     * always carries an id, but a process composing output for in-memory
     * entities does not. A key that can collide is worse than no key, so there is
     * none. This matches the sibling fragment cache, whose
     * {@see SchemaJsonLdFragmentCache::keyFor()} already returns null without a
     * real string id.
     *
     * @param  EntryContract|Term  $contextEntity  Route-bound entry or term providing locale and id
     * @param  array{subject?: mixed, website?: mixed, webpage?: mixed, main_content?: mixed, page_url?: mixed, main_content_type?: mixed}  $tagParams  Raw tag overrides from the template
     * @param  string|null  $subjectEntryId  Normalized subject slot entry id
     * @param  string|null  $websiteEntryId  Normalized website slot entry id
     * @param  string|null  $webpageEntryId  Normalized webpage slot entry id
     * @param  string|null  $mainContentEntryId  Normalized main content slot entry id
     * @return string|null Colon-delimited cache key, or null when the context entity has no persisted id
     */
    public function cacheKey(
        EntryContract|Term $contextEntity,
        array $tagParams,
        ?string $subjectEntryId,
        ?string $websiteEntryId,
        ?string $webpageEntryId,
        ?string $mainContentEntryId
    ): ?string {
        // Resolve a stable identifier for the context entity. Without one there
        // is no key that can safely distinguish this entity from another, so
        // refuse to build one at all; see the note above.
        $contextId = $this->resolveContextEntityId($contextEntity);

        if ($contextId === null) {
            return null;
        }

        // Read the current bust generation for key segregation
        $bust = $this->currentBust();

        // Resolve the active site handle for the request context
        /** @var \Statamic\Sites\Site $currentSite */
        $currentSite = Site::current();
        $handle = $currentSite->handle();
        // The key joins its segments as text, so a scalar handle reads the same cast or not
        // @pest-mutate-ignore: RemoveStringCast
        $siteHandle = is_scalar($handle) ? (string) $handle : '';

        // Resolve the locale segment from the route-bound entity
        $locale = $this->resolveLocaleForContextEntity($contextEntity);

        // Fingerprint normalized tag overrides so distinct CP values do not collide
        $overrideFingerprint = $this->tagOverrideFingerprint($tagParams);

        // Fingerprint normalized slot entry ids as a single digest
        $slotsFingerprint = hash(
            'xxh128',
            json_encode(
                [
                    $subjectEntryId,
                    $websiteEntryId,
                    $webpageEntryId,
                    $mainContentEntryId,
                ],
                JSON_THROW_ON_ERROR
            )
        );

        // Assemble the colon-delimited cache key segments
        return implode(
            ':',
            [
                'schema_templates',
                'json_ld',
                'v'.$bust,
                $siteHandle,
                $locale,
                $contextId,
                $slotsFingerprint,
                $overrideFingerprint,
            ]
        );
    }

    /**
     * Hash normalized tag override parameters so distinct CP overrides do not collide.
     *
     * @param  array{subject?: mixed, website?: mixed, webpage?: mixed, main_content?: mixed, page_url?: mixed, main_content_type?: mixed}  $tagParams  Raw tag overrides from the template
     * @return string xxh128 digest of normalized slot override strings
     */
    private function tagOverrideFingerprint(
        array $tagParams
    ): string {
        // Build a stable associative map of stringified override slot values
        $normalized = [
            'subject' => $this->stringifyTagParam($tagParams['subject'] ?? null),
            'website' => $this->stringifyTagParam($tagParams['website'] ?? null),
            'webpage' => $this->stringifyTagParam($tagParams['webpage'] ?? null),
            'main_content' => $this->stringifyTagParam($tagParams['main_content'] ?? null),
        ];

        // Add what the page says about itself only where it does, so that every other page
        // keeps the key, and with it the stored copy, that it already has
        foreach (['page_url', 'main_content_type'] as $parameter) {
            $value = $this->stringifyTagParam($tagParams[$parameter] ?? null);

            if ($value !== '') {
                $normalized[$parameter] = $value;
            }
        }

        // Hash the normalized map as JSON for a stable fingerprint
        return hash(
            'xxh128',
            json_encode(
                $normalized,
                JSON_THROW_ON_ERROR
            )
        );
    }

    /**
     * Normalize a single tag parameter to a stable string for fingerprinting.
     *
     * @param  mixed  $value  Raw Antlers tag argument (scalar, array, or null)
     * @return string Stable string token; empty when absent or not representable
     */
    private function stringifyTagParam(
        mixed $value
    ): string {
        // Coerce array tag arguments using the first non-empty scalar element
        if (\is_array($value)) {
            // Read the first element for a simple list-like tag argument
            $first = reset($value);

            // Return the first element as a string when it is scalar
            return \is_scalar($first) ? (string) $first : '';
        }

        // Coerce scalar values to string for fingerprinting
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * Resolve the locale string for cache key segregation from the context entity.
     *
     * @param  EntryContract|Term  $contextEntity  Route-bound entry or term
     * @return string Locale or site language string used in cache keys
     */
    private function resolveLocaleForContextEntity(
        EntryContract|Term $contextEntity
    ): string {
        // Use the entry locale when the context is a Statamic entry model
        if ($contextEntity instanceof EntryModel) {
            // Read the entry locale value for stringification
            $entryLocale = $contextEntity->locale();

            return \is_scalar($entryLocale) ? (string) $entryLocale : '';
        }

        // Use the localized term locale when the context is a localized term
        if ($contextEntity instanceof LocalizedTerm) {
            // Read the localized term locale value for stringification
            $termLocale = $contextEntity->locale();

            return \is_scalar($termLocale) ? (string) $termLocale : '';
        }

        // Fall back to the current site language for other context types
        /** @var \Statamic\Sites\Site $currentSite */
        $currentSite = Site::current();

        // Read the site language value for stringification
        $siteLang = $currentSite->lang();

        return \is_scalar($siteLang) ? (string) $siteLang : '';
    }

    /**
     * Resolve a stable identifier for the context entity for cache key segregation.
     *
     * Returns null when the entity carries no persisted id, which means the
     * whole entry must not be cached; see {@see cacheKey()} for why that is the only
     * safe answer.
     *
     * @param  EntryContract|Term  $contextEntity  Route-bound entry or term
     * @return string|null Entry or term id, or null when the entity has no stable identity
     */
    private function resolveContextEntityId(
        EntryContract|Term $contextEntity
    ): ?string {
        // Attempt to read a string id from the context entity when available
        if (method_exists($contextEntity, 'id')) {
            try {
                // Read the identifier value from the entity
                $id = $contextEntity->id();

                // Check if the identifier is a non-empty string
                if (\is_string($id) && $id !== '') {
                    return $id;
                }
            } catch (\Throwable) {
                // Partial test doubles may omit id(); treat as no stable identity
            }
        }

        // No persisted id: the caller must not cache this entity's output.
        return null;
    }

    /**
     * Read a configuration value and coerce it to a string for cache key material.
     *
     * @param  string  $key  Dot-notated configuration key
     * @return string Stringified configuration value, or empty string when not scalar
     */
    private function stringConfig(
        string $key
    ): string {
        // Read the raw configuration value
        $value = config($key);

        // Coerce scalar configuration values to string, otherwise use an empty token
        return \is_scalar($value) ? (string) $value : '';
    }
}
