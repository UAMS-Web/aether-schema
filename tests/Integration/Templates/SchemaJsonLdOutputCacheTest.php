<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Mockery\MockInterface;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Site;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;
use UAMSWeb\Aether\Schema\Templates\SupersededSchemaJsonLdRebuild;

covers(SchemaJsonLdOutputCache::class);

/**
 * Unit tests for JSON-LD output cache busting, last bump metadata, and cache key
 * material.
 *
 * Every mutant of the class is killed by this file alone, without
 *
 * @command  vendor/bin/pest tests/Integration/Templates/SchemaJsonLdOutputCacheTest.php
 */
it('increments the generation counter when bumped', function (): void {
    // Reset the cache store so bust and metadata keys start clean
    Cache::flush();

    // Instantiate the cache helper under test
    $cache = new SchemaJsonLdOutputCache;

    // Check the bust counter starts at zero before any bump
    expect($cache->currentBust())->toBe(0);

    // Bump the bust counter and persist last bump metadata for the CP utility
    $cache->bump();

    // Check the bust counter reflects the incremented generation
    expect($cache->currentBust())->toBe(1);

    // Read the last bump metadata blob written alongside the bump
    $meta = $cache->lastBumpMeta();

    // Assert last bump metadata includes the new bust value and a timestamp
    expect($meta)->toBeArray();
    expect(data_get($meta, 'bust'))->toBe(1);
    expect(data_get($meta, 'at'))->not->toBeEmpty();
});

it('changes the cache key after a bump', function (): void {
    // Reset the cache store so bust generation starts at zero
    Cache::flush();

    // Build a mocked entry that supplies stable id and locale for key material
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn('entry-abc');
    $entry->shouldReceive('locale')->andReturn('default');

    // Instantiate the cache helper under test
    $cache = new SchemaJsonLdOutputCache;

    // Compute a deterministic cache key before bumping the generation
    $first = $cache->cacheKey(
        $entry,
        [],
        's1',
        'w1',
        null,
        null
    );

    // Bump the bust counter so subsequent keys use a new generation segment
    $cache->bump();

    // Compute the cache key again with the same slot inputs after the bump
    $second = $cache->cacheKey(
        $entry,
        [],
        's1',
        'w1',
        null,
        null
    );

    // Check the key string changed across the bump boundary
    expect($second)->not->toBe($first);

    // Check the post-bump key advertises the incremented generation marker
    expect($second)->toContain(':v1:');
});

it('refuses to key an entity that has no persisted id', function (): void {
    // Reset the cache store so bust generation starts at zero
    Cache::flush();

    // An entity whose id() is empty has no stable identity to key on
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn('');
    $entry->shouldReceive('locale')->andReturn('default');

    $cache = new SchemaJsonLdOutputCache;

    expect($cache->cacheKey($entry, [], 's1', 'w1', null, null))->toBeNull();
});

it('rests on a premise that still holds: PHP recycles a freed object hash', function (): void {
    // ---
    // The premise behind the guard below, asserted rather than assumed: a key built
    // from `spl_object_hash()` would be built from a memory address. Free an
    // object and the next allocation is handed the same string, so two unrelated
    // id-less entities in one process could share a cache key.
    //
    // A plain class rather than a Mockery double on purpose: Mockery retains
    // every mock in its container until `Mockery::close()`, so `unset()` does
    // not free one and the hash is never recycled. An earlier draft of this
    // test used a mock and its own control caught it.
    // ---
    $recycled = new class
    {
        public int $x = 1;
    };

    $firstHash = spl_object_hash($recycled);
    unset($recycled);

    $replacement = new class
    {
        public int $x = 1;
    };

    expect(spl_object_hash($replacement))->toBe(
        $firstHash,
        'PHP no longer recycles object hashes; the recycled-hash hazard may have changed shape'
    );
});

it('yields no key for any id-less entity, so two cannot collide', function (): void {
    Cache::flush();

    $cache = new SchemaJsonLdOutputCache;

    // Two distinct entities, both without a persisted id. Whatever object
    // hashes they happen to get (recycled or not), neither can be keyed, so
    // there is nothing for one to collide with in the other's slot.
    /** @var EntryModel&MockInterface $first */
    $first = Mockery::mock(EntryModel::class);
    $first->shouldReceive('id')->andReturn('');
    $first->shouldReceive('locale')->andReturn('default');

    /** @var EntryModel&MockInterface $second */
    $second = Mockery::mock(EntryModel::class);
    $second->shouldReceive('id')->andReturn('');
    $second->shouldReceive('locale')->andReturn('default');

    expect($cache->cacheKey($first, [], 's1', 'w1', null, null))->toBeNull();
    expect($cache->cacheKey($second, [], 's1', 'w1', null, null))->toBeNull();

    // Positive control: a real id still keys, so the fix declines the unsafe
    // case rather than disabling the cache outright.
    /** @var EntryModel&MockInterface $identified */
    $identified = Mockery::mock(EntryModel::class);
    $identified->shouldReceive('id')->andReturn('entry-abc');
    $identified->shouldReceive('locale')->andReturn('default');

    expect($cache->cacheKey($identified, [], 's1', 'w1', null, null))
        ->toBeString()
        ->toContain('entry-abc');
});

/**
 * Build a mocked entry with a fixed id and locale.
 *
 * @param  mixed  $id  Value id() returns.
 * @param  mixed  $locale  Value locale() returns.
 */
function outputCacheEntry(mixed $id, mixed $locale = 'fr'): EntryModel
{
    /** @var EntryModel&MockInterface $entry */
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn($id);
    $entry->shouldReceive('locale')->andReturn($locale);

    return $entry;
}

/**
 * The current site's handle and language as strings.
 *
 * @return array{handle: string, lang: string}
 */
function outputCacheSite(): array
{
    /** @var Statamic\Sites\Site $site */
    $site = Site::current();
    $handle = $site->handle();
    $lang = $site->lang();

    return [
        'handle' => \is_string($handle) ? $handle : '',
        'lang' => \is_string($lang) ? $lang : '',
    ];
}

/**
 * The fingerprint the class computes for a normalized override map.
 *
 * @param  array<string, string>  $normalized  Expected normalized slot strings.
 */
function outputCacheOverrideFingerprint(array $normalized): string
{
    return hash('xxh128', json_encode($normalized, JSON_THROW_ON_ERROR));
}

it('reads the bust counter from the configured key and clamps it to a non-negative integer', function (mixed $stored, int $expected): void {
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.bust_cache_key', 'custom-bust-key');
    Cache::forever('custom-bust-key', $stored);

    expect((new SchemaJsonLdOutputCache)->currentBust())->toBe($expected);
})->with([
    'integer' => [4, 4],
    'numeric string' => ['7', 7],
    'float string' => ['2.9', 2],
    'negative' => [-5, 0],
    'non-numeric' => ['abc', 0],
    'array' => [[3], 0],
]);

it('treats an unset bust counter as generation zero', function (): void {
    Cache::flush();

    expect((new SchemaJsonLdOutputCache)->currentBust())->toBe(0);
});

it('writes the bumped counter and a timestamped meta row under the configured keys', function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-01-02 03:04:05');
    Config::set('schema_templates.json_ld_cache.bust_cache_key', 'custom-bust-key');
    Config::set('schema_templates.json_ld_cache.last_bump_meta_key', 'custom-meta-key');
    Cache::forever('custom-bust-key', 2);

    (new SchemaJsonLdOutputCache)->bump();

    expect(Cache::get('custom-bust-key'))->toBe(3)
        ->and(Cache::get('custom-meta-key'))->toBe(['bust' => 3, 'at' => '2026-01-02T03:04:05+00:00']);

    // Forever: the rows outlive any finite TTL
    Carbon::setTestNow('2036-01-02 03:04:05');
    expect(Cache::get('custom-bust-key'))->toBe(3)
        ->and(Cache::get('custom-meta-key'))->toBeArray();

    Carbon::setTestNow();
});

it('normalizes the last bump meta row, or reads null when it is unusable', function (mixed $raw, ?array $expected): void {
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.last_bump_meta_key', 'custom-meta-key');
    Cache::forever('custom-meta-key', $raw);

    expect((new SchemaJsonLdOutputCache)->lastBumpMeta())->toBe($expected);
})->with([
    'well formed' => [['bust' => 3, 'at' => 'then'], ['bust' => 3, 'at' => 'then']],
    'scalar strings' => [['bust' => '4', 'at' => 5], ['bust' => 4, 'at' => '5']],
    'non-scalar values' => [['bust' => [1], 'at' => ['x']], ['bust' => 0, 'at' => '']],
    'missing bust' => [['at' => 'then'], null],
    'missing at' => [['bust' => 3], null],
    'not an array' => ['row', null],
]);

it('reads null last bump meta when never bumped', function (): void {
    Cache::flush();

    expect((new SchemaJsonLdOutputCache)->lastBumpMeta())->toBeNull();
});

it('stores the warm summary forever under the configured key and reads it back', function (): void {
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.last_warm_meta_key', 'custom-warm-key');
    $cache = new SchemaJsonLdOutputCache;

    expect($cache->lastWarmSummary())->toBeNull();

    $cache->storeLastWarmSummary(['urls' => 3, 'at' => 'then']);

    Carbon::setTestNow(now()->addYears(10));
    expect(Cache::get('custom-warm-key'))->toBe(['urls' => 3, 'at' => 'then'])
        ->and($cache->lastWarmSummary())->toBe(['urls' => 3, 'at' => 'then']);
    Carbon::setTestNow();

    Cache::forever('custom-warm-key', 'not a row');
    expect($cache->lastWarmSummary())->toBeNull();
});

it('assembles every cache key segment in order', function (): void {
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.bust_cache_key', 'output-bust-key');
    Cache::forever('output-bust-key', 2);

    $key = (new SchemaJsonLdOutputCache)->cacheKey(outputCacheEntry('entry-abc'), [], 's1', 'w1', null, null);

    expect($key)->toBe(implode(':', [
        'schema_templates',
        'json_ld',
        'v2',
        outputCacheSite()['handle'],
        'fr',
        'entry-abc',
        'd72a49fc7ce0ff55fd8521c34f772020',
        '71328c4f5b87f22303ddb6a4291c3538',
    ]));
});

it('fingerprints the slot ids in their positional order', function (): void {
    Cache::flush();

    $key = (new SchemaJsonLdOutputCache)->cacheKey(outputCacheEntry('entry-abc'), [], null, null, 'p', 'c');

    expect(explode(':', (string) $key)[6])->toBe('2b4a5675b7b4a65a231ca0f1d03e049e');
});

it('fingerprints normalized tag overrides', function (array $tagParams, array $normalized): void {
    /** @var array<string, string> $normalized */
    /** @var array{subject?: mixed, website?: mixed, webpage?: mixed, main_content?: mixed} $tagParams */
    Cache::flush();

    $key = (new SchemaJsonLdOutputCache)->cacheKey(outputCacheEntry('entry-abc'), $tagParams, null, null, null, null);

    expect(explode(':', (string) $key)[7])->toBe(outputCacheOverrideFingerprint($normalized));
})->with([
    'scalars' => [
        ['subject' => 'a', 'website' => 5, 'webpage' => '', 'main_content' => 'm'],
        ['subject' => 'a', 'website' => '5', 'webpage' => '', 'main_content' => 'm'],
    ],
    'arrays take their first element' => [
        ['subject' => ['s', 'z'], 'website' => [0], 'webpage' => ['0'], 'main_content' => [true]],
        ['subject' => 's', 'website' => '0', 'webpage' => '0', 'main_content' => '1'],
    ],
    'unusable first elements' => [
        ['subject' => [false, 'x'], 'website' => [null, 'x'], 'webpage' => ['', 'x'], 'main_content' => [['x']]],
        ['subject' => '', 'website' => '', 'webpage' => '', 'main_content' => ''],
    ],
    'null, empty and non-scalar values' => [
        ['subject' => null, 'website' => '', 'webpage' => new stdClass, 'main_content' => []],
        ['subject' => '', 'website' => '', 'webpage' => '', 'main_content' => ''],
    ],
    'false and zero are kept' => [
        ['subject' => false, 'website' => 0, 'webpage' => '0', 'main_content' => 0.5],
        ['subject' => '', 'website' => '0', 'webpage' => '0', 'main_content' => '0.5'],
    ],
]);

it('takes the locale segment from the entry, the localized term, or the site', function (): void {
    Cache::flush();
    $cache = new SchemaJsonLdOutputCache;

    /** @var LocalizedTerm&MockInterface $localized */
    $localized = Mockery::mock(LocalizedTerm::class);
    $localized->shouldReceive('id')->andReturn('tags::one');
    $localized->shouldReceive('locale')->andReturn('es');

    /** @var TaxonomyTerm&MockInterface $term */
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('id')->andReturn('tags::two');
    $term->shouldNotReceive('locale');

    expect(explode(':', (string) $cache->cacheKey(outputCacheEntry('e1', 'de'), [], null, null, null, null))[4])->toBe('de')
        ->and(explode(':', (string) $cache->cacheKey(outputCacheEntry('e1', null), [], null, null, null, null))[4])->toBe('')
        ->and(explode(':', (string) $cache->cacheKey($localized, [], null, null, null, null))[4])->toBe('es')
        ->and(explode(':', (string) $cache->cacheKey($term, [], null, null, null, null))[4])->toBe(outputCacheSite()['lang'])
        ->and(outputCacheSite()['lang'])->not->toBe('');
});

it('reads a null locale segment for a localized term without a scalar locale', function (): void {
    Cache::flush();

    /** @var LocalizedTerm&MockInterface $localized */
    $localized = Mockery::mock(LocalizedTerm::class);
    $localized->shouldReceive('id')->andReturn('tags::one');
    $localized->shouldReceive('locale')->andReturn(null);

    expect(explode(':', (string) (new SchemaJsonLdOutputCache)->cacheKey($localized, [], null, null, null, null))[4])->toBe('');
});

it('refuses to key an entity whose id is unusable', function (EntryContract $entity): void {
    Cache::flush();

    expect((new SchemaJsonLdOutputCache)->cacheKey($entity, [], 's1', null, null, null))->toBeNull();
})->with([
    'non-string id' => fn (): EntryModel => outputCacheEntry(5),
    'id() throws' => function (): EntryModel {
        /** @var EntryModel&MockInterface $entry */
        $entry = Mockery::mock(EntryModel::class);
        $entry->shouldReceive('id')->andThrow(new RuntimeException('no id'));
        $entry->shouldReceive('locale')->andReturn('fr');

        return $entry;
    },
    'no id() method' => function (): EntryContract {
        /** @var EntryContract&MockInterface $entry */
        $entry = Mockery::mock(EntryContract::class);

        return $entry;
    },
]);

it('uses empty site and locale segments when the site reports non-scalar values', function (): void {
    Cache::flush();
    /** @var Statamic\Sites\Site&MockInterface $site */
    $site = Mockery::mock(Statamic\Sites\Site::class);
    $site->shouldReceive('handle')->andReturn(null);
    $site->shouldReceive('lang')->andReturn(null);
    Site::shouldReceive('current')->andReturn($site);

    /** @var TaxonomyTerm&MockInterface $term */
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('id')->andReturn('tags::two');

    $segments = explode(':', (string) (new SchemaJsonLdOutputCache)->cacheKey($term, [], null, null, null, null));

    expect($segments[3])->toBe('')
        ->and($segments[4])->toBe('');
});

it('stringifies a scalar locale and site language', function (): void {
    Cache::flush();
    /** @var Statamic\Sites\Site&MockInterface $site */
    $site = Mockery::mock(Statamic\Sites\Site::class);
    $site->shouldReceive('handle')->andReturn('default');
    $site->shouldReceive('lang')->andReturn(7);
    Site::shouldReceive('current')->andReturn($site);
    $cache = new SchemaJsonLdOutputCache;

    /** @var LocalizedTerm&MockInterface $localized */
    $localized = Mockery::mock(LocalizedTerm::class);
    $localized->shouldReceive('id')->andReturn('tags::one');
    $localized->shouldReceive('locale')->andReturn(6);

    /** @var TaxonomyTerm&MockInterface $term */
    $term = Mockery::mock(TaxonomyTerm::class);
    $term->shouldReceive('id')->andReturn('tags::two');

    expect(explode(':', (string) $cache->cacheKey(outputCacheEntry('e1', 5), [], null, null, null, null))[4])->toBe('5')
        ->and(explode(':', (string) $cache->cacheKey($localized, [], null, null, null, null))[4])->toBe('6')
        ->and(explode(':', (string) $cache->cacheKey($term, [], null, null, null, null))[4])->toBe('7');
});

it('stringifies a scalar configured key and reads a non-scalar one as empty', function (mixed $configured, string $key): void {
    Cache::flush();
    Config::set('schema_templates.json_ld_cache.bust_cache_key', $configured);
    Cache::forever($key, 6);

    expect((new SchemaJsonLdOutputCache)->currentBust())->toBe(6);
})->with([
    'integer' => [5, '5'],
    'array' => [['x'], ''],
]);

// ---
// remember(): serving without waiting for a rebuild
// ---

/**
 * A compose closure that counts its calls and returns a numbered tag.
 *
 * @param  int  $calls  Call count, by reference.
 * @return Closure(): string
 */
function outputCacheCountingCompose(int &$calls): Closure
{
    return function () use (&$calls): string {
        $calls++;

        return '<script>'.$calls.'</script>';
    };
}

/**
 * Run the callbacks deferred until after the response, as the HTTP kernel does
 * once a response is sent, and clear them.
 */
function outputCacheRunAfterResponse(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

/**
 * How many callbacks are waiting to run after the response.
 */
function outputCacheDeferredCount(): int
{
    return count(app(DeferredCallbackCollection::class));
}

beforeEach(function (): void {
    Cache::flush();
    outputCacheRunAfterResponse();
    Config::set('schema_templates.json_ld_cache.rebuild_lock_seconds', 300);
});

it('names the last-good key after the generation-scoped key, with the clear epoch for its generation', function (): void {
    $cache = new SchemaJsonLdOutputCache;

    expect($cache->lastGoodKey('schema_templates:json_ld:v12:default:en:ctx-1:aa:bb'))
        ->toBe('schema_templates:json_ld_last:e0:default:en:ctx-1:aa:bb')
        ->and($cache->lastGoodKey('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb'))
        ->toBe($cache->lastGoodKey('schema_templates:json_ld:v7:default:en:ctx-1:aa:bb'));
});

it('composes inline once and stores both keys when nothing has been built', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $calls = 0;

    expect($cache->remember($key, 60, outputCacheCountingCompose($calls)))->toBe('<script>1</script>')
        ->and($cache->remember($key, 60, outputCacheCountingCompose($calls)))->toBe('<script>1</script>')
        ->and($calls)->toBe(1)
        ->and(Cache::get($key))->toBe('<script>1</script>')
        ->and(Cache::get($cache->lastGoodKey($key)))->toBe('<script>1</script>')
        ->and(outputCacheDeferredCount())->toBe(0);
});

it('stores the generation-scoped payload for the given TTL only', function (): void {
    $this->freezeTime();
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $calls = 0;

    $cache->remember($key, 60, outputCacheCountingCompose($calls));
    $this->travel(59)->seconds();
    $atFiftyNine = Cache::get($key);
    $this->travel(2)->seconds();

    expect($atFiftyNine)->toBe('<script>1</script>')
        ->and(Cache::get($key))->toBeNull()
        ->and(Cache::get($cache->lastGoodKey($key)))->toBe('<script>1</script>');
});

it('serves the last-good payload after a bust and rebuilds after the response', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $before = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $after = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    $calls = 0;
    $cache->remember($before, 60, outputCacheCountingCompose($calls));
    $cache->bump();

    $served = $cache->remember($after, 60, outputCacheCountingCompose($calls));
    $callsBeforeResponse = $calls;
    outputCacheRunAfterResponse();

    expect($served)->toBe('<script>1</script>')
        ->and($callsBeforeResponse)->toBe(1)
        ->and($calls)->toBe(2)
        ->and($cache->remember($after, 60, outputCacheCountingCompose($calls)))->toBe('<script>2</script>')
        ->and(Cache::get($cache->lastGoodKey($after)))->toBe('<script>2</script>')
        ->and($calls)->toBe(2);
});

it('serves the last-good payload after the TTL and rebuilds after the response', function (): void {
    $this->freezeTime();
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $calls = 0;
    $cache->remember($key, 60, outputCacheCountingCompose($calls));
    $this->travel(61)->seconds();

    $served = $cache->remember($key, 60, outputCacheCountingCompose($calls));
    $callsBeforeResponse = $calls;
    outputCacheRunAfterResponse();

    expect($served)->toBe('<script>1</script>')
        ->and($callsBeforeResponse)->toBe(1)
        ->and($cache->remember($key, 60, outputCacheCountingCompose($calls)))->toBe('<script>2</script>')
        ->and($calls)->toBe(2);
});

it('queues one rebuild when one request reads the same stale key twice', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $cache->remember('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));
    $cache->bump();

    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';

    $cache->remember($key, 60, outputCacheCountingCompose($calls));
    $cache->remember($key, 60, outputCacheCountingCompose($calls));

    $queued = outputCacheDeferredCount();
    outputCacheRunAfterResponse();

    expect($queued)->toBe(1)
        ->and($calls)->toBe(2);
});

it('composes nothing while another request holds the rebuild lock', function (bool $withLastGood): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    if ($withLastGood) {
        Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
    }
    $held = Cache::lock($key.':rebuild', 60);
    expect($held->get())->toBeTrue();
    $calls = 0;

    $served = $cache->remember($key, 60, outputCacheCountingCompose($calls));
    outputCacheRunAfterResponse();
    $held->release();

    expect($served)->toBe($withLastGood ? '<script>last</script>' : '')
        ->and($calls)->toBe(0)
        ->and(Cache::get($key))->toBeNull();
})->with([
    'with a last-good payload' => [true],
    'with nothing built' => [false],
]);

it('marks the request when it serves previous or missing JSON-LD', function (bool $withLastGood, bool $lockHeld, bool $leftOut, bool $incomplete): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    if ($withLastGood) {
        Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
    }
    $held = Cache::lock($key.':rebuild', 60);
    if ($lockHeld) {
        expect($held->get())->toBeTrue();
    }
    $calls = 0;

    $served = $cache->remember($key, 60, outputCacheCountingCompose($calls));
    outputCacheRunAfterResponse();
    $held->release();

    expect($served === '')->toBe($leftOut)
        ->and(request()->attributes->get(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE))->toBe($incomplete ? true : null);
})->with([
    'composed inline' => [false, false, false, false],
    'last-good served, rebuild queued' => [true, false, false, true],
    'last-good served with the rebuild lock held' => [true, true, false, true],
    'nothing built while another request rebuilds' => [false, true, true, true],
]);

it('lets the next rebuild run once a rebuild has released its lock', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $cache->remember('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));
    $cache->bump();
    $cache->remember('schema_templates:json_ld:v1:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));
    outputCacheRunAfterResponse();

    expect(Cache::lock('schema_templates:json_ld:v1:default:en:ctx-1:aa:bb:rebuild', 1)->get())->toBeTrue()
        ->and(Cache::lock('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb:rebuild', 1)->get())->toBeTrue();
});

it('releases the rebuild lock when the compose throws', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';

    expect(fn (): string => $cache->remember($key, 60, fn (): never => throw new RuntimeException('compose failed')))
        ->toThrow(RuntimeException::class, 'compose failed')
        ->and(Cache::lock($key.':rebuild', 1)->get())->toBeTrue()
        ->and(Cache::get($cache->lastGoodKey($key)))->toBeNull();
});

it('skips the compose when a payload was stored before the deferred rebuild ran', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $cache->bump();

    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
    $calls = 0;

    $cache->remember($key, 60, outputCacheCountingCompose($calls));
    Cache::put($key, '<script>other request</script>', 60);
    outputCacheRunAfterResponse();

    expect($calls)->toBe(0)
        ->and(Cache::get($cache->lastGoodKey($key)))->toBe('<script>last</script>');
});

it('holds the rebuild lock for the configured time', function (mixed $configured, int $expected): void {
    $this->freezeTime();
    Config::set('schema_templates.json_ld_cache.rebuild_lock_seconds', $configured);
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $observed = [];
    $probe = function () use ($key, $expected, &$observed): string {
        $this->travel($expected - 1)->seconds();
        $observed[] = Cache::lock($key.':rebuild', 1)->get();
        $this->travel(1)->seconds();
        $observed[] = Cache::lock($key.':rebuild', 1)->get();

        return '<script>x</script>';
    };

    $cache->remember($key, 3600, $probe);

    expect($observed)->toBe([false, true]);
})->with([
    'configured' => [120, 120],
    'numeric string' => ['45', 45],
    'null' => [null, 300],
    'not numeric' => ['soon', 300],
    'below one' => [0, 1],
]);

it('reads the clear epoch as zero when the stored value is not a number', function (mixed $stored): void {
    Cache::forever('schema_templates:json_ld:clear_epoch', $stored);
    $cache = new SchemaJsonLdOutputCache;

    expect($cache->lastGoodKey('schema_templates:json_ld:v3:default:en:ctx-1:aa:bb'))
        ->toBe('schema_templates:json_ld_last:e0:default:en:ctx-1:aa:bb');
})->with([
    'text' => ['soon'],
    'negative' => [-4],
]);

it('drops the last-good copies on clear, so the next read composes inline', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $cache->remember('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));

    $cache->clear();

    $served = $cache->remember('schema_templates:json_ld:v1:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));

    expect($cache->currentBust())->toBe(1)
        ->and($cache->lastGoodKey('schema_templates:json_ld:v1:default:en:ctx-1:aa:bb'))
        ->toBe('schema_templates:json_ld_last:e1:default:en:ctx-1:aa:bb')
        ->and($served)->toBe('<script>2</script>')
        ->and(outputCacheDeferredCount())->toBe(0);
});

it('rebuilds inline outside a web request', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $cache->remember('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));
    $cache->bump();

    $environment = app()['env'];
    app()['env'] = 'production';

    try {
        $served = $cache->remember('schema_templates:json_ld:v1:default:en:ctx-1:aa:bb', 60, outputCacheCountingCompose($calls));
    } finally {
        app()['env'] = $environment;
    }

    expect($served)->toBe('<script>2</script>')
        ->and(outputCacheDeferredCount())->toBe(0);
});

it('serves the last-good payload outside a web request while another request holds the lock', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
    $held = Cache::lock($key.':rebuild', 60);
    expect($held->get())->toBeTrue();
    $environment = app()['env'];
    app()['env'] = 'production';
    $calls = 0;

    try {
        $served = $cache->remember($key, 60, outputCacheCountingCompose($calls));
    } finally {
        app()['env'] = $environment;
        $held->release();
    }

    expect($served)->toBe('<script>last</script>')
        ->and($calls)->toBe(0);
});

it('holds back further rebuilds for the lock period after a deferred rebuild fails', function (): void {
    $this->freezeTime();
    Config::set('schema_templates.json_ld_cache.rebuild_lock_seconds', 120);
    $cache = new SchemaJsonLdOutputCache;
    $cache->bump();

    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
    $failing = fn (): never => throw new RuntimeException('compose failed');

    expect($cache->remember($key, 60, $failing))->toBe('<script>last</script>');
    outputCacheRunAfterResponse();
    $marked = Cache::get($key.':failed');
    $this->travel(119)->seconds();
    request()->attributes->remove(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE);
    $whileMarked = $cache->remember($key, 60, $failing);
    $incompleteWhileMarked = request()->attributes->get(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE);
    $queuedWhileMarked = outputCacheDeferredCount();
    $this->travel(1)->seconds();
    $cache->remember($key, 60, $failing);

    expect($marked)->toBeTrue()
        ->and($whileMarked)->toBe('<script>last</script>')
        ->and($incompleteWhileMarked)->toBeTrue()
        ->and($queuedWhileMarked)->toBe(0)
        ->and(outputCacheDeferredCount())->toBe(1);
});

it('leaves no failure marker when an inline compose fails', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';

    expect(fn (): string => $cache->remember($key, 60, fn (): never => throw new RuntimeException('compose failed')))
        ->toThrow(RuntimeException::class)
        ->and(Cache::get($key.':failed'))->toBeNull();
});

it('skips a queued rebuild whose generation is already outdated', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $old = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $cache->bump();
    Cache::forever($cache->lastGoodKey($old), '<script>newer</script>');
    $calls = 0;

    $cache->remember($old, 60, outputCacheCountingCompose($calls));
    outputCacheRunAfterResponse();

    expect($calls)->toBe(0)
        ->and(Cache::get($old))->toBeNull()
        ->and(Cache::get($old.':failed'))->toBeNull()
        ->and(Cache::get($cache->lastGoodKey($old)))->toBe('<script>newer</script>');
});

it('stops the running rebuild and skips the queued middle rebuild across three rapid publishes', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $first = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    $second = 'schema_templates:json_ld:v2:default:en:ctx-1:aa:bb';
    $third = 'schema_templates:json_ld:v3:default:en:ctx-1:aa:bb';
    $lastGood = $cache->lastGoodKey($first);
    Cache::forever($lastGood, '<script>previous</script>');
    $steps = [];
    $servedDuringPublishes = [];

    $cache->bump();
    $served = $cache->remember($first, 60, function (?Closure $checkpoint = null) use ($cache, $second, $third, &$steps, &$servedDuringPublishes): string {
        $steps[] = 'first started';
        $cache->bump();
        $servedDuringPublishes[] = $cache->remember($second, 60, function () use (&$steps): string {
            $steps[] = 'second started';

            return '<script>second</script>';
        });
        $cache->bump();
        $servedDuringPublishes[] = $cache->remember($third, 60, function () use (&$steps): string {
            $steps[] = 'third started';

            return '<script>third</script>';
        });

        try {
            $checkpoint?->__invoke();
        } catch (Throwable $throwable) {
            throw new RuntimeException('The template engine wrapped the stop', previous: $throwable);
        }

        $steps[] = 'first finished';

        return '<script>first</script>';
    });
    expect($served)->toBe('<script>previous</script>')
        ->and($steps)->toBe([]);

    outputCacheRunAfterResponse();

    $lock = Cache::lock($first.':rebuild', 1);
    expect($lock->get())->toBeTrue();
    $lock->release();

    expect($steps)->toBe(['first started', 'third started'])
        ->and($servedDuringPublishes)->toBe(['<script>previous</script>', '<script>previous</script>'])
        ->and(Cache::get($first))->toBeNull()
        ->and(Cache::get($first.':failed'))->toBeNull()
        ->and(Cache::get($second))->toBeNull()
        ->and(Cache::get($second.':failed'))->toBeNull()
        ->and(Cache::get($third))->toBe('<script>third</script>')
        ->and(Cache::get($lastGood))->toBe('<script>third</script>');
});

it('finishes an inline compose on an empty cache even when a publish arrives during it', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $first = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $next = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    $lastGood = $cache->lastGoodKey($first);
    $sawCheckpoint = false;

    $served = $cache->remember($first, 60, function (?Closure $checkpoint = null) use ($cache, &$sawCheckpoint): string {
        $sawCheckpoint = $checkpoint instanceof Closure;
        $cache->bump();

        return '<script>inline</script>';
    });

    expect($served)->toBe('<script>inline</script>')
        ->and($sawCheckpoint)->toBeFalse()
        ->and(outputCacheDeferredCount())->toBe(0)
        ->and(Cache::get($lastGood))->toBeNull()
        ->and(Cache::get($next))->toBeNull();

    expect($cache->remember($next, 60, fn (): string => '<script>current</script>'))->toBe('<script>current</script>')
        ->and(Cache::get($lastGood))->toBe('<script>current</script>');
});

it('still marks a real deferred rebuild failure when publishing makes its generation outdated', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $lastGood = $cache->lastGoodKey($key);
    Cache::forever($lastGood, '<script>previous</script>');
    $ran = false;

    $cache->remember($key, 60, function () use ($cache, &$ran): never {
        $ran = true;
        $cache->bump();

        throw new RuntimeException('Template rendering failed', previous: new LogicException('Missing schema data'));
    });
    outputCacheRunAfterResponse();

    $lock = Cache::lock($key.':rebuild', 1);
    expect($lock->get())->toBeTrue();
    $lock->release();

    expect($ran)->toBeTrue()
        ->and(Cache::get($key.':failed'))->toBeTrue()
        ->and(Cache::get($key))->toBeNull()
        ->and(Cache::get($lastGood))->toBe('<script>previous</script>');
});

it('drops the result when a publish arrives after the last checkpoint', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $lastGood = $cache->lastGoodKey($key);
    Cache::forever($lastGood, '<script>previous</script>');
    $ran = false;

    $cache->remember($key, 60, function (?Closure $checkpoint = null) use ($cache, &$ran): string {
        $checkpoint?->__invoke();
        $ran = true;
        $cache->bump();

        return '<script>finished after the new publish</script>';
    });
    outputCacheRunAfterResponse();

    expect($ran)->toBeTrue()
        ->and(Cache::get($key))->toBeNull()
        ->and(Cache::get($key.':failed'))->toBeNull()
        ->and(Cache::get($lastGood))->toBe('<script>previous</script>');
});

it('names the deferred rebuild after its key', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    Cache::forever($cache->lastGoodKey($key), '<script>last</script>');

    $cache->remember($key, 60, outputCacheCountingCompose($calls));

    expect(outputCacheDeferredCount())->toBe(1)
        ->and(data_get(app(DeferredCallbackCollection::class)[0], 'name'))->toBe('schema-json-ld-rebuild:'.$key);
});

it('tells the page cache which key a deferred rebuild will refresh, and that none can be named once the reads disagree or the rebuild is held back', function (array $reads, bool $failedMarker, bool $lockHeld, string|false|null $expected): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $reads = array_map(static fn (mixed $read): string => \is_string($read) ? $read : throw new LogicException('A dataset key must be a string'), $reads);

    foreach ($reads as $key) {
        Cache::forever($cache->lastGoodKey($key), '<script>last</script>');
        if ($failedMarker) {
            Cache::put($key.':failed', true, 60);
        }
    }
    $held = Cache::lock($reads[0].':rebuild', 60);
    if ($lockHeld) {
        expect($held->get())->toBeTrue();
    }

    foreach ($reads as $key) {
        $cache->remember($key, 60, outputCacheCountingCompose($calls));
    }
    outputCacheRunAfterResponse();
    $held->release();

    expect(request()->attributes->get(SchemaJsonLdOutputCache::DEFERRED_CACHE_KEY_ATTRIBUTE))->toBe($expected);
})->with(function (): array {
    $one = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    $other = 'schema_templates:json_ld:v1:default:en:ctx-2:aa:bb';

    return [
        'one deferred rebuild' => [[$one], false, false, $one],
        'the same key read twice' => [[$one, $one], false, false, $one],
        'two different keys' => [[$one, $other], false, false, false],
        'a recent failure holds the rebuild back' => [[$one], true, false, false],
        'the lock is held, which the queued rebuild meets only later' => [[$one], false, true, $one],
    ];
});

it('names no key for the page cache when nothing was built and another request rebuilds', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $calls = 0;
    $key = 'schema_templates:json_ld:v1:default:en:ctx-1:aa:bb';
    $held = Cache::lock($key.':rebuild', 60);
    expect($held->get())->toBeTrue();

    $cache->remember($key, 60, outputCacheCountingCompose($calls));
    $held->release();

    expect(request()->attributes->get(SchemaJsonLdOutputCache::DEFERRED_CACHE_KEY_ATTRIBUTE))->toBeFalse();
});

it('holds the rebuild lock for five minutes when the setting is not in the configuration at all', function (): void {
    $this->freezeTime();
    /** @var array<string, mixed> $settings */
    $settings = config('schema_templates.json_ld_cache');
    unset($settings['rebuild_lock_seconds']);
    Config::set('schema_templates.json_ld_cache', $settings);
    $cache = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v0:default:en:ctx-1:aa:bb';
    $observed = [];
    $probe = function () use ($key, &$observed): string {
        $this->travel(299)->seconds();
        $observed[] = Cache::lock($key.':rebuild', 1)->get();
        $this->travel(1)->seconds();
        $observed[] = Cache::lock($key.':rebuild', 1)->get();

        return '<script>x</script>';
    };

    $cache->remember($key, 3600, $probe);

    expect($observed)->toBe([false, true]);
});

it('reads a clear epoch stored as a numeric string as a whole number', function (): void {
    Cache::forever(Config::string('schema_templates.json_ld_cache.clear_epoch_cache_key'), '3');

    expect((new SchemaJsonLdOutputCache)->lastGoodKey('schema_templates:json_ld:v0:a'))
        ->toBe('schema_templates:json_ld_last:e3:a');
});

it('counts a key as current only for its whole generation segment', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $cache->bump();

    $isCurrent = new ReflectionMethod($cache, 'isCurrentGeneration');

    expect($isCurrent->invoke($cache, 'schema_templates:json_ld:v1:a'))->toBeTrue()
        ->and($isCurrent->invoke($cache, 'schema_templates:json_ld:v10:a'))->toBeFalse()
        ->and($isCurrent->invoke($cache, 'schema_templates:json_ld:v0:a'))->toBeFalse();
});

it('checks the generation at a checkpoint at most once per interval', function (): void {
    $cache = new SchemaJsonLdOutputCache;
    $intervalNs = new ReflectionClassConstant(SchemaJsonLdOutputCache::class, 'REBUILD_CHECK_INTERVAL_NS')->getValue();
    if (! \is_int($intervalNs)) {
        throw new LogicException('The check interval constant is not an integer');
    }
    $unseen = false;

    // A pause longer than the interval between the two calls would void the second step, so that step is tried again
    for ($attempt = 0; $attempt < 20 && ! $unseen; $attempt++) {
        Cache::flush();
        $key = 'schema_templates:json_ld:v0:a';
        $checkpoint = new ReflectionMethod($cache, 'rebuildCheckpoint')->invoke($cache, $key);
        if (! $checkpoint instanceof Closure) {
            throw new LogicException('The checkpoint is not a closure');
        }
        $started = hrtime(true);

        // The first call checks, and stays quiet while the generation is current
        $checkpoint();
        $cache->bump();

        // A second call inside the interval does not look at the generation, so a publish since goes unseen
        $checkpoint();
        $unseen = hrtime(true) - $started < $intervalNs;
    }

    expect($unseen)->toBeTrue();

    // Once the interval has passed, the next call sees the publish and stops the rebuild
    usleep((int) ($intervalNs / 1000) + 10_000);

    expect($checkpoint(...))->toThrow(SupersededSchemaJsonLdRebuild::class);
});
