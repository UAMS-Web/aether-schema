<?php

declare(strict_types=1);

// cspell:ignore Uncacheable (Statamic's `X-Statamic-Uncacheable` header)

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
use Statamic\StaticCaching\NoCache\Session as NoCacheSession;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

// cspell:ignore Cachers (Statamic's `Statamic\StaticCaching\Cachers` namespace)

/**
 * Statamic only saves pages that serve current JSON-LD when schema is enabled.
 *
 * The middleware adds `X-Statamic-Uncacheable` when the request carries
 * {@see SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE}. The header only works if
 * the middleware runs inside Statamic's static cache middleware, so the order
 * on a frontend route is pinned too, and one test drives the real static cache
 * middleware around a cacher that records each page it is asked to store.
 */
covers(MarkIncompleteSchemaUncacheable::class);

/**
 * Run the middleware around a page with current or incomplete JSON-LD.
 */
function incompleteSchemaResponse(bool $incomplete): SymfonyResponse
{
    $request = Request::create('http://localhost/left-out-probe');

    return (new MarkIncompleteSchemaUncacheable)->handle($request, function (Request $inner) use ($incomplete): Response {
        if ($incomplete) {
            $inner->attributes->set(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE, true);
        }

        return new Response('<html><body>page</body></html>');
    });
}

/**
 * How many times Statamic's static cache middleware stores a page rendered
 * through this middleware, with current or incomplete JSON-LD.
 */
function incompleteSchemaStoredCount(bool $incomplete): int
{
    $stored = 0;
    $cacher = new class(Cache::store(), ['base_url' => 'http://localhost'], function () use (&$stored): void {
        $stored++;
    }) extends ApplicationCacher
    {
        /**
         * @param  array<string, string>  $config
         * @param  Closure(): void  $onStore
         */
        public function __construct(Repository $cache, array $config, private readonly Closure $onStore)
        {
            parent::__construct($cache, $config);
        }

        public function cachePage(Request $request, $content): void
        {
            ($this->onStore)();
        }
    };
    $request = Request::create('http://localhost/schema-cache-probe-'.($incomplete ? 'incomplete' : 'current'));
    $staticCache = new StaticCacheMiddleware($cacher, app(NoCacheSession::class));

    $staticCache->handle(
        $request,
        fn (Request $outer): SymfonyResponse => (new MarkIncompleteSchemaUncacheable)->handle(
            $outer,
            function (Request $inner) use ($incomplete): Response {
                if ($incomplete) {
                    $inner->attributes->set(SchemaJsonLdOutputCache::INCOMPLETE_ATTRIBUTE, true);
                }

                return new Response('<html><body>page</body></html>');
            }
        )
    );

    return $stored;
}

it('marks the response uncacheable when current JSON-LD is unavailable', function (): void {
    expect(incompleteSchemaResponse(true)->headers->get('X-Statamic-Uncacheable'))->toBe('true');
});

it('leaves a page with current JSON-LD cacheable', function (): void {
    expect(incompleteSchemaResponse(false)->headers->has('X-Statamic-Uncacheable'))->toBeFalse();
});

it('keeps pages without current JSON-LD out of the static cache', function (): void {
    expect(incompleteSchemaStoredCount(true))->toBe(0)
        ->and(incompleteSchemaStoredCount(false))->toBe(1);
});

it('serves rebuilt JSON-LD on the next request without storing the previous payload as a page', function (): void {
    config(['cache.default' => 'array']);

    $url = 'http://localhost/schema-rebuild-probe';
    $schema = new SchemaJsonLdOutputCache;
    $key = 'schema_templates:json_ld:v'.$schema->currentBust().':default:en:rebuild-probe:aa:bb';
    $previous = '<script type="application/ld+json">{"name":"Before"}</script>';
    $rebuilt = '<script type="application/ld+json">{"name":"After"}</script>';
    Cache::forever($schema->lastGoodKey($key), $previous);

    $render = function () use ($url, $schema, $key, $rebuilt): SymfonyResponse {
        $request = Request::create($url);
        app()->instance('request', $request);
        $cacher = new ApplicationCacher(Cache::store(), ['base_url' => 'http://localhost']);
        $staticCache = new StaticCacheMiddleware($cacher, app(NoCacheSession::class));

        $response = $staticCache->handle(
            $request,
            fn (Request $outer): SymfonyResponse => (new MarkIncompleteSchemaUncacheable)->handle(
                $outer,
                fn (): Response => new Response('<html>'.$schema->remember($key, 60, fn (): string => $rebuilt).'</html>')
            )
        );
        if (! $response instanceof SymfonyResponse) {
            throw new RuntimeException('The static cache middleware did not return an HTTP response.');
        }

        event(new ResponsePrepared($request, $response));

        return $response;
    };

    $first = $render();
    $cacher = new ApplicationCacher(Cache::store(), ['base_url' => 'http://localhost']);
    $storedBeforeRebuild = $cacher->hasCachedPage(Request::create($url));
    app(DeferredCallbackCollection::class)->invoke();
    $next = $render();

    expect($first->getContent())->toContain($previous)
        ->and($storedBeforeRebuild)->toBeFalse()
        ->and($next->getContent())->toContain($rebuilt)
        ->and($cacher->hasCachedPage(Request::create($url)))->toBeTrue();
});

it('runs inside the static cache middleware on a frontend route', function (): void {
    $route = app('router')->getRoutes()->match(Request::create('/left-out-probe'));
    $middleware = array_values(array_filter(
        app('router')->gatherRouteMiddleware($route),
        is_string(...)
    ));

    $cache = array_search(StaticCacheMiddleware::class, $middleware, true);
    $guard = array_search(MarkIncompleteSchemaUncacheable::class, $middleware, true);

    expect($cache)->toBeInt()
        ->and($guard)->toBeInt()
        ->and($guard > $cache)->toBeTrue();
});
