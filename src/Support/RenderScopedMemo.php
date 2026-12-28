<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Support;

use ArrayObject;
use Closure;
use Illuminate\Http\Request;
use WeakMap;

/**
 * Memoization that lives only while one JSON-LD compose runs.
 *
 * {@see RequestAttributeMemo} lasts as long as the request, so it suits values
 * nothing can change underneath it. A compose reads entries and terms many times
 * for the same identifier; those reads repeat within one build and must not
 * outlive it, because the next compose, including a deferred rebuild that runs
 * after the response, has to see the content as it stands then.
 *
 * Outside a render {@see self::remember()} calls the factory every time.
 */
final class RenderScopedMemo
{
    private const string ATTRIBUTE = '_app_schema_render_scoped_memo';

    /**
     * Open a render scope on the current request.
     *
     * @return Request|null The request that now owns the scope, or null when a scope is
     *                      already open (the caller is nested) or no request is bound
     */
    public static function begin(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();

        if ($request->attributes->has(self::ATTRIBUTE)) {
            return null;
        }

        $request->attributes->set(self::ATTRIBUTE, new ArrayObject);

        return $request;
    }

    /**
     * Close the scope the matching {@see self::begin()} opened.
     *
     * @param  Request|null  $request  What {@see self::begin()} returned
     */
    public static function end(?Request $request): void
    {
        $request?->attributes->remove(self::ATTRIBUTE);
    }

    /**
     * Return the value stored for a bucket and key during this render, or build and store it.
     *
     * A null result is stored too, so an identifier that does not exist is looked up once.
     *
     * @template TValue
     *
     * @param  string  $bucket  Names what is memoized, so two kinds of key never collide
     * @param  string  $key  Identifier within the bucket
     * @param  Closure(): TValue  $factory  Builds the value on a miss
     * @return TValue
     */
    public static function remember(string $bucket, string $key, Closure $factory): mixed
    {
        $memo = app()->bound('request') ? request()->attributes->get(self::ATTRIBUTE) : null;

        if (! $memo instanceof ArrayObject) {
            return $factory();
        }

        $slot = $bucket."\0".$key;

        if (! $memo->offsetExists($slot)) {
            $memo[$slot] = $factory();
        }

        return $memo[$slot];
    }

    /**
     * Return the value stored for an object during this render, or build and store it.
     *
     * The object itself is the key, so an object that is freed can never be mistaken for a
     * later one that reuses its identifier.
     *
     * @template TValue
     *
     * @param  object  $subject  The object the value is derived from
     * @param  string  $bucket  Names what is memoized, so two derivations of one object never collide
     * @param  Closure(): TValue  $factory  Builds the value on a miss
     * @return TValue
     */
    public static function rememberFor(object $subject, string $bucket, Closure $factory): mixed
    {
        $memo = app()->bound('request') ? request()->attributes->get(self::ATTRIBUTE) : null;

        if (! $memo instanceof ArrayObject) {
            return $factory();
        }

        $slot = "\0object\0".$bucket;

        if (! $memo->offsetExists($slot)) {
            $memo[$slot] = new WeakMap;
        }

        /** @var WeakMap<object, mixed> $map */
        $map = $memo[$slot];

        if (! $map->offsetExists($subject)) {
            $map[$subject] = $factory();
        }

        return $map[$subject];
    }
}
