<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaJsonLdCacheController;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

covers(SchemaJsonLdCacheController::class);

/**
 * `SchemaJsonLdCacheController` renders the Control Panel utility for the schema JSON-LD output
 * cache, and clears or warms that cache.
 *
 * The cache runs on the test environment's array store. The warm command is replaced through
 * the `Artisan` facade, so no page is rendered. The acting user is never saved, so nothing is
 * written to the `users` submodule.
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('json-ld-cache-user');
    $user->email('json-ld-cache@example.test');
    $user->makeSuper();

    actingAs($user);

    $this->timeLimit = (int) ini_get('max_execution_time');
});

afterEach(function (): void {
    // The warm action raises the time limit for the rest of the process
    set_time_limit($this->timeLimit);
});

/**
 * The URL of a JSON-LD cache route.
 */
function jsonLdCacheRoute(string $action): string
{
    return mustBeString(cp_route('schema-templates.json-ld-cache.'.$action), 'the route');
}

/**
 * Stand in for the console kernel behind `Artisan`, which Testbench declares final.
 */
function jsonLdCacheConsole(): MockInterface
{
    $kernel = double(Kernel::class);
    Artisan::swap($kernel);

    return $kernel;
}

/**
 * Expect one call of the warm command with these options, printing this output.
 *
 * @param  array<string, string>  $options
 */
function jsonLdCacheWarmCommand(array $options, string $output): void
{
    $kernel = jsonLdCacheConsole();
    $kernel->shouldReceive('call')->once()->with('schema-templates:warm-json-ld-cache', $options)->andReturn(0);
    $kernel->shouldReceive('output')->once()->andReturn($output);
}

it('refuses each action to a user without the permission', function (): void {
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === 'manage schema json ld cache' ? false : null);
    jsonLdCacheConsole()->shouldReceive('call')->never();
    $bust = app(SchemaJsonLdOutputCache::class)->currentBust();

    getJson(jsonLdCacheRoute('index'))->assertForbidden();
    postJson(jsonLdCacheRoute('clear'))->assertForbidden();
    postJson(jsonLdCacheRoute('warm'))->assertForbidden();

    expect(app(SchemaJsonLdOutputCache::class)->currentBust())->toBe($bust)
        ->and(ini_get('max_execution_time'))->not->toBe('600');
});

it('shows the cache state and the two action URLs', function (): void {
    config([
        'schema_templates.json_ld_cache.ttl_seconds' => '120',
        'statamic.system.display_timezone' => 'America/Chicago',
    ]);
    $cache = app(SchemaJsonLdOutputCache::class);
    $cache->bump();

    get(jsonLdCacheRoute('index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('aether-schema::SchemaTemplatesJsonLdCache', false)
            ->where('enabled', true)
            ->where('ttlSeconds', 120)
            ->where('bust', $cache->currentBust())
            ->where('lastBump', $cache->lastBumpMeta())
            ->where('lastWarm', $cache->lastWarmSummary())
            ->where('clearUrl', jsonLdCacheRoute('clear'))
            ->where('warmUrl', jsonLdCacheRoute('warm'))
            ->where('displayTimezone', 'America/Chicago'));

    expect($cache->lastBumpMeta())->not->toBeNull();
});

it('reports the cache enabled only when both of its switches are on', function (mixed $enabled, mixed $outputEnabled, bool $expected): void {
    config([
        'schema_templates.json_ld_cache.enabled' => $enabled,
        'schema_templates.json_ld_cache.output_enabled' => $outputEnabled,
    ]);

    get(jsonLdCacheRoute('index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('enabled', $expected)->etc());
})->with([
    'both on' => [true, true, true],
    'both on, as numbers' => [1, 1, true],
    'master switch off' => [false, true, false],
    'output switch off' => [true, false, false],
    'both off' => [false, false, false],
    'both unset' => [null, null, false],
]);

it('reads each switch as on when it is not configured', function (string $unset): void {
    config(['schema_templates.json_ld_cache.enabled' => false, 'schema_templates.json_ld_cache.output_enabled' => false]);
    $jsonLdCache = mustBeArray(config('schema_templates.json_ld_cache'), 'the config');
    unset($jsonLdCache['enabled'], $jsonLdCache['output_enabled']);
    $jsonLdCache[$unset === 'enabled' ? 'output_enabled' : 'enabled'] = true;
    config(['schema_templates.json_ld_cache' => $jsonLdCache]);

    get(jsonLdCacheRoute('index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('enabled', true)->etc());
})->with(['enabled', 'output_enabled']);

it('reports the time to live in whole seconds, and none below zero', function (mixed $ttl, int $expected): void {
    config(['schema_templates.json_ld_cache.ttl_seconds' => $ttl]);

    get(jsonLdCacheRoute('index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('ttlSeconds', $expected)->etc());
})->with([
    'a number' => [900, 900],
    'digits' => ['45', 45],
    'zero' => [0, 0],
    'one' => [1, 1],
    'negative' => [-5, 0],
    'negative one' => [-1, 0],
    'not a number' => ['soon', 0],
    'nothing' => [null, 0],
]);

it('reports an hour when no time to live is configured', function (): void {
    $jsonLdCache = mustBeArray(config('schema_templates.json_ld_cache'), 'the config');
    unset($jsonLdCache['ttl_seconds']);
    config(['schema_templates.json_ld_cache' => $jsonLdCache]);

    get(jsonLdCacheRoute('index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('ttlSeconds', 3600)->etc());
});

it('clears the cache by bumping its generation, and returns to the page it came from', function (): void {
    $cache = app(SchemaJsonLdOutputCache::class);
    $bust = $cache->currentBust();
    $lastGood = $cache->lastGoodKey('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb');

    from('/cp/somewhere')->post(jsonLdCacheRoute('clear'))
        ->assertRedirect('/cp/somewhere')
        ->assertSessionHas('success', 'Schema JSON-LD cache cleared.');

    expect($cache->currentBust())->toBe($bust + 1)
        ->and($cache->lastGoodKey('schema_templates:json_ld:v0:default:en:ctx-1:aa:bb'))->not->toBe($lastGood);
});

it('warms the cache for one site, and flashes what the command printed', function (): void {
    jsonLdCacheWarmCommand(['--site' => 'default'], "  Warmed 12 pages.\n");

    from('/cp/somewhere')->post(jsonLdCacheRoute('warm'), ['site' => 'default'])
        ->assertRedirect('/cp/somewhere')
        ->assertSessionHas('success', 'Warmed 12 pages.');

    // A full warm can outlast the default limit
    expect(ini_get('max_execution_time'))->toBe('600');
});

it('warms every site when no site name is given', function (mixed $site): void {
    jsonLdCacheWarmCommand([], 'Warmed every site.');

    post(jsonLdCacheRoute('warm'), ['site' => $site])
        ->assertSessionHas('success', 'Warmed every site.');
})->with([
    'empty' => [''],
    'a list' => [['default']],
    'missing' => [null],
]);

it('flashes a default message when the command prints nothing', function (): void {
    jsonLdCacheWarmCommand([], '');

    post(jsonLdCacheRoute('warm'))
        ->assertSessionHas('success', 'Schema JSON-LD warm completed.');
});

it('warms every site when called with an empty site name directly', function (): void {
    // The middleware turns an empty field into null before a request reaches the route
    jsonLdCacheWarmCommand([], 'Warmed every site.');

    app(SchemaJsonLdCacheController::class)->warm(Request::create('/', 'POST', ['site' => '']));

    expect(session('success'))->toBe('Warmed every site.');
});
