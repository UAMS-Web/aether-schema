<?php

declare(strict_types=1);
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdOutputCache;

/**
 * Schema Templates settings: composition profiling and the JSON-LD caches.
 *
 * The add-on merges these under the host's `config/schema_templates.php`. A host
 * publishes this file with `php artisan vendor:publish
 * --tag=aether-schema-templates-config`.
 *
 * `json_ld_cache.ttl_seconds` bounds staleness for a content change that nothing
 * invalidates. The lists of what invalidates and what to warm are empty here,
 * because the handles belong to the host.
 *
 * The listener that reads those lists, the warm command and the Control Panel
 * actions named below move here in a later release; until then the host
 * provides them, and setting a list here does nothing without it.
 */
return [

    /**
     * Logs compose time and uncached blueprint augment totals once per JSON-LD
     * compose. `top_n` caps the per-request profile samples.
     */
    'json_ld_compose_profile' => [
        'enabled' => (bool) env('SCHEMA_LD_PROFILE', false),
        'top_n' => (int) env('SCHEMA_LD_PROFILE_TOP_N', 10),
    ],

    'json_ld_cache' => [

        /**
         * Master switch for every JSON-LD cache layer. False disables both the page
         * output cache and the page-invariant fragment cache below, whatever their
         * own switches say.
         *
         * Controlled by `SCHEMA_JSON_LD_CACHE_ENABLED`; defaults to true when the variable
         * is unset. Turn an individual layer off with `output_enabled` /
         * `fragments_enabled` rather than with this flag.
         */
        'enabled' => (bool) env('SCHEMA_JSON_LD_CACHE_ENABLED', true),

        /**
         * Whether cached JSON-LD script payloads may be read from the store when the tag
         * renders — the per-page output cache keyed by
         * {@see SchemaJsonLdOutputCache::cacheKey()}.
         *
         * Separate from `enabled`, so the output cache can be switched off without
         * switching off `fragments_enabled`. An entity with no id is never cached.
         *
         * Controlled by `SCHEMA_JSON_LD_OUTPUT_CACHE_ENABLED`; defaults to true.
         */
        'output_enabled' => (bool) env('SCHEMA_JSON_LD_OUTPUT_CACHE_ENABLED', true),

        /**
         * Time-to-live in seconds for each cached script payload. Prefer
         * invalidation via bust counter; TTL bounds staleness if a listener
         * misses a content change.
         *
         * A value of zero or less also bypasses the output cache, independently of
         * `output_enabled`.
         */
        'ttl_seconds' => (int) env('SCHEMA_JSON_LD_CACHE_TTL', 3600),

        /**
         * How long one request may hold the lock that rebuilds a page's JSON-LD
         * output, in seconds. Set it above the slowest compose: a lock
         * that lapses mid-compose lets a second request compose the same page.
         *
         * Refresh window: after a content change or the TTL above, the first
         * web request for a page serves its previous JSON-LD and rebuilds it
         * after the response; requests after that rebuild finishes serve the
         * new JSON-LD. A console render (the static site generator) rebuilds
         * inline instead. Disabling schema for a page, or removing the page,
         * takes effect on the next request, because neither reaches the cache.
         * An entry a page only references (a person, an organization) is the
         * exception: after it is unpublished or deleted, the page's previous
         * JSON-LD, which still includes it, is served once more on the page's
         * next request, whenever that comes. The CP **Clear** action and
         * `schema-templates:clear-json-ld-cache` drop every previous copy.
         *
         * Controlled by `SCHEMA_JSON_LD_REBUILD_LOCK_SECONDS`; defaults to 300.
         */
        'rebuild_lock_seconds' => (int) env('SCHEMA_JSON_LD_REBUILD_LOCK_SECONDS', 300),

        /**
         * Whether page-invariant relationship fragments (global-set targets built
         * with `merge_source_context="false"`, e.g. `founder` / `accountable_person`
         * / `media_contact` people) are cached across requests so only the first
         * compose after a bust pays their build cost. Keys embed the
         * bust generation and `ttl_seconds` bounds staleness, matching page output.
         */
        'fragments_enabled' => (bool) env('SCHEMA_JSON_LD_FRAGMENT_CACHE_ENABLED', true),

        /**
         * Cache key for the monotonic bust counter (incremented on clear and
         * on configured content saves).
         */
        'bust_cache_key' => 'schema_templates:json_ld:bust',

        /**
         * Cache key for the clear epoch, incremented only by the CP **Clear**
         * action and `schema-templates:clear-json-ld-cache`. It is part of every
         * last-good key, so a clear drops the copies a bust keeps.
         */
        'clear_epoch_cache_key' => 'schema_templates:json_ld:clear_epoch',

        /**
         * ISO8601 timestamp of the last bust (for CP display).
         */
        'last_bump_meta_key' => 'schema_templates:json_ld:last_bump',

        /**
         * Summary array from the last warm command (for CP display).
         */
        'last_warm_meta_key' => 'schema_templates:json_ld:last_warm',

        /**
         * Entry collection handles whose saves bump the bust counter.
         */
        'invalidate_entry_collections' => [],

        /**
         * Global set handles whose saves bump the bust counter (e.g., multisite
         * overrides used by schema cascade).
         */
        'invalidate_global_set_handles' => [],

        /**
         * Taxonomy handles whose term saves bump the bust counter.
         */
        'invalidate_taxonomies' => [
            // e.g., 'tags',
        ],

        /**
         * Options for the Artisan warmer and CP action that request published entry URLs
         * so front-end JSON-LD responses populate the output cache.
         *
         * Read by `schema-templates:warm-json-ld-cache` and the JSON-LD cache utility in
         * the Statamic control panel.
         */
        'warm' => [

            /**
             * Optional site handle used when `$globalSet->in($site)` has no localized
             * row for a referenced global set; null uses `Site::default()->handle()`.
             */
            'global_fallback_site_handle' => null,

            /**
             * Global fields whose values are Statamic entry ids, grouped by the entry
             * collection those ids belong to. Keys must be collection handles (e.g.
             * `schema_objects`, `people`). Values are dotted references
             * `{global_set_handle}.{field_handle}`.
             *
             * `schema_objects`: ids are recorded for the warm summary (audit); other
             * collections: each published entry’s `absoluteUrl()` is requested.
             */
            'global_entry_fields_by_collection' => [],

            /**
             * Globals whose values point at taxonomy terms; resolve each term then read
             * `term_entries_field` and warm entry ids found there. Use
             * `term_entries_field_collection_handle` when the linked entries collection
             * is ambiguous; omit to infer from each resolved entry.
             *
             * `schema_objects`: record ids in the warm summary; other collections:
             * request each published entry URL.
             */
            'global_taxonomy_entry_traversals' => [],

            /**
             * Collection handle for the routed tree that contains the site homepage.
             */
            'homepage_collection_handle' => 'pages',

            /**
             * URIs tried in order with `Entry::findByUri($uri, $site->handle())` until
             * a published homepage in `homepage_collection_handle` is found.
             */
            'homepage_uri_candidates' => [
                '/',
            ],
        ],
    ],
];
