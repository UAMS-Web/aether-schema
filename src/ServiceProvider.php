<?php

declare(strict_types=1);

// cspell:ignore Uncacheable (Statamic's `X-Statamic-Uncacheable` header)

namespace UAMSWeb\Aether\Schema;

use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Routing\Router;
use Statamic\Fields\FieldRepository;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\Schema\Commands\SchemaTemplatesClearJsonLdCache;
use UAMSWeb\Aether\Schema\Commands\SchemaTemplatesWarmJsonLdCache;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;
use UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. Register the add-on's tags, fieldtypes, listeners, routes and
 * the like here, using the properties `AddonServiceProvider` documents, or in
 * `bootAddon()` for anything that needs Statamic booted first.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The add-on's tags that schema templates call from content. Statamic parses
     * that Antlers as user content, where only listed tags run.
     *
     * @var list<string>
     */
    private const array CONTENT_TAGS = [
        'get_schema_slot',
        'get_schema_slot:*',
        'schema_country',
        'schema_country:*',
        'schema_template_node',
        'schema_template_node:*',
        'schema_thing_from_relationship',
        'schema_thing_from_relationship:*',
        'schema_thing_refs',
        'schema_thing_refs:*',
    ];

    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * Merge the `schema_templates` defaults, wrap Statamic's field repository,
     * and bind the merger registry before any provider boots, so another package
     * can register its mergers from its own `boot()`.
     */
    public function register(): void
    {
        parent::register();

        $this->mergeSchemaTemplatesConfig();

        $this->app->extend(
            FieldRepository::class,
            static fn (FieldRepository $repository): SchemaFieldRepository => new SchemaFieldRepository($repository)
        );

        $this->app->singleton(IdentifierMergerRegistry::class);
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        $this->publishes(
            [__DIR__.'/../config/schema_templates.php' => config_path('schema_templates.php')],
            'aether-schema-templates-config'
        );

        $this->allowContentTags();

        // Statamic registers add-on commands in the console only, and a host's
        // Control Panel calls these two from a web request.
        $this->commands([
            SchemaTemplatesClearJsonLdCache::class,
            SchemaTemplatesWarmJsonLdCache::class,
        ]);

        // Statamic has added its static cache middleware by now. The guard must run
        // inside it, to set its header before the cache decides to store the page.
        $this->app->make(Router::class)->pushMiddlewareToGroup(
            'statamic.web',
            MarkIncompleteSchemaUncacheable::class
        );
    }

    /**
     * Add the tags schema templates call to Statamic's content allow list,
     * keeping what the host lists. A host blocks one by listing its name followed
     * by `:*` in `statamic.antlers.guardedContentTags`.
     */
    private function allowContentTags(): void
    {
        // An unset list means Statamic's defaults, which `@default` keeps
        // Statamic casts a single string to a list, so it is read the same way here
        $listed = (array) (config('statamic.antlers.allowedContentTags') ?? '@default');

        $missing = array_filter(self::CONTENT_TAGS, static fn (string $tag): bool => ! \in_array($tag, $listed, true));

        config()->set('statamic.antlers.allowedContentTags', [...array_values($listed), ...array_values($missing)]);
    }

    /**
     * Merge the add-on's `schema_templates` defaults under the host's values.
     *
     * `json_ld_cache` is merged one level down, so a host that sets one of its
     * keys keeps the other defaults. A list, such as
     * `invalidate_entry_collections`, is replaced whole.
     */
    private function mergeSchemaTemplatesConfig(): void
    {
        // A cached configuration already holds the merged values
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        /** @var array{json_ld_cache: array<string, mixed>} $defaults */
        $defaults = require __DIR__.'/../config/schema_templates.php';

        $config = $this->app->make('config');
        $host = $config->get('schema_templates', []);
        $host = \is_array($host) ? $host : [];

        $merged = array_replace($defaults, $host);

        if (\is_array($host['json_ld_cache'] ?? null)) {
            $merged['json_ld_cache'] = array_replace($defaults['json_ld_cache'], $host['json_ld_cache']);
        }

        $config->set('schema_templates', $merged);
    }
}
