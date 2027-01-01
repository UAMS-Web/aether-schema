<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;

/**
 * Keeps referenced fieldset fields for the whole of a frontend page request.
 *
 * Statamic rebuilds a blueprint's fields many times while a page renders, and
 * each rebuild resolves every `field: fieldset.handle` reference again. Only
 * `GET` and `HEAD` requests keep them: a request that can write reads fieldsets
 * as Statamic does. Control Panel routes, console commands and queue jobs do
 * not run this middleware.
 */
final class KeepReferencedFields
{
    /**
     * Keep referenced fields while the page is built.
     *
     * @param  Request  $request  The incoming frontend request
     * @param  Closure(Request): Response  $next  The rest of the pipeline
     * @return Response The response, unchanged
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodCacheable()) {
            return $next($request);
        }

        $fieldCacheRequest = SchemaFieldRepository::beginRender();

        try {
            return $next($request);
        } finally {
            SchemaFieldRepository::endRender($fieldCacheRequest);
        }
    }
}
