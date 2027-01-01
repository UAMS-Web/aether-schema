<?php

declare(strict_types=1);

// cspell:ignore Uncacheable (Statamic's `X-Statamic-Uncacheable` header)

namespace UAMSWeb\Aether\Schema;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\CP\Navigation\NavItem;
use Statamic\Events\FieldsetDeleted;
use Statamic\Events\FieldsetReset;
use Statamic\Events\FieldsetSaved;
use Statamic\Facades\Blueprint;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use Statamic\Fields\FieldRepository;
use Statamic\Providers\AddonServiceProvider;
use UAMSWeb\Aether\Schema\Commands\SchemaTemplatesClearJsonLdCache;
use UAMSWeb\Aether\Schema\Commands\SchemaTemplatesWarmJsonLdCache;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaBlueprintDefaultsController;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaJsonLdCacheController;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaObjectReplicatorDataController;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSectionDefaultsController;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSiteDefaultsController;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaTemplatesIndexController;
use UAMSWeb\Aether\Schema\Http\Middleware\KeepReferencedFields;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;
use UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry;
use UAMSWeb\Aether\Schema\Support\SchemaObjectsCollection;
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
     * that Antlers as user content, where only listed tags run, and its `@default`
     * entry covers a host's own `App\Tags` classes but no add-on's.
     *
     * @var list<string>
     */
    private const array CONTENT_TAGS = [
        'get_schema_slot',
        'get_schema_slot:*',
        'schema_administrative_areas',
        'schema_administrative_areas:*',
        'schema_amenity_features',
        'schema_amenity_features:*',
        'schema_country',
        'schema_country:*',
        'schema_geo_coordinates',
        'schema_geo_coordinates:*',
        'schema_language',
        'schema_language:*',
        'schema_languages',
        'schema_languages:*',
        'schema_location_contact_points',
        'schema_location_contact_points:*',
        'schema_location_identifiers',
        'schema_location_identifiers:*',
        'schema_medical_codes',
        'schema_medical_codes:*',
        'schema_object',
        'schema_object:*',
        'schema_object_tag',
        'schema_object_tag:*',
        'schema_org_term_uris',
        'schema_org_term_uris:*',
        'schema_payment_methods',
        'schema_payment_methods:*',
        'schema_place',
        'schema_place:*',
        'schema_pronounceable_text',
        'schema_pronounceable_text:*',
        'schema_pronouns',
        'schema_pronouns:*',
        'schema_subject_matter_keywords',
        'schema_subject_matter_keywords:*',
        'schema_template_node',
        'schema_template_node:*',
        'schema_thing_from_relationship',
        'schema_thing_from_relationship:*',
        'schema_thing_refs',
        'schema_thing_refs:*',
    ];

    /**
     * The add-on's modifiers that schema templates call from content, for the
     * same reason as `CONTENT_TAGS`.
     *
     * @var list<string>
     */
    private const array CONTENT_MODIFIERS = [
        'digital_source_type_value_schema',
    ];

    /**
     * The permissions of the Schema Templates screens, with their labels, keyed by
     * the Inertia prop that tells a page the user holds each.
     */
    private const array ABILITIES = [
        'canEditSchemaSiteDefaults' => ['edit schema site defaults', 'Edit Schema Site Defaults'],
        'canEditSchemaSectionDefaults' => ['edit schema section defaults', 'Edit Schema Section Defaults'],
        'canEditSchemaBlueprintDefaults' => ['edit schema blueprint defaults', 'Edit Schema Blueprint Defaults'],
        'canManageSchemaJsonLdCache' => ['manage schema json ld cache', 'Manage Schema JSON-LD cache'],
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
        // The framework's register() is empty, so dropping this call changes nothing; it is kept for the contract a subclass inherits
        // @pest-mutate-ignore: RemoveMethodCall
        parent::register();

        $this->mergeSchemaTemplatesConfig();
        $this->mergeConfigFrom(__DIR__.'/../config/schema_object.php', 'schema_object');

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
        $this->publishes(
            [__DIR__.'/../config/schema_object.php' => config_path('schema_object.php')],
            'aether-schema-object-config'
        );

        $this->allowContentTags();
        $this->allowContentModifiers();
        $this->bootScreens();
        $this->bootSchemaObject();

        // Statamic registers add-on commands in the console only, and the Control
        // Panel warm action calls the warm command from a web request.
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

        // Frontend pages keep referenced fields, and drop them if a fieldset changes
        $this->app->make(Router::class)->pushMiddlewareToGroup('statamic.web', KeepReferencedFields::class);
        Event::listen(
            [FieldsetSaved::class, FieldsetDeleted::class, FieldsetReset::class],
            static function (): void {
                SchemaFieldRepository::forget();
            }
        );
    }

    /**
     * Add the tags schema templates call to Statamic's content allow list,
     * keeping what the host lists. A host blocks one by listing its name followed
     * by `:*` in `statamic.antlers.guardedContentTags`.
     */
    private function allowContentTags(): void
    {
        $this->allowInContent('allowedContentTags', self::CONTENT_TAGS);
    }

    /**
     * Add the modifiers schema templates call to Statamic's content allow list,
     * keeping what the host lists. A host blocks one by listing its name in
     * `statamic.antlers.guardedContentModifiers`.
     */
    private function allowContentModifiers(): void
    {
        $this->allowInContent('allowedContentModifiers', self::CONTENT_MODIFIERS);
    }

    /**
     * Add names to one of Statamic's content allow lists, after what the host lists.
     *
     * @param  string  $key  The list's key under `statamic.antlers`.
     * @param  list<string>  $names  The names to add where the host does not list them.
     */
    private function allowInContent(string $key, array $names): void
    {
        // An unset list means Statamic's defaults, which `@default` keeps
        // Statamic casts a single string to a list, so it is read the same way here
        $listed = (array) (config('statamic.antlers.'.$key) ?? '@default');

        $missing = array_filter($names, static fn (string $name): bool => ! \in_array($name, $listed, true));

        config()->set('statamic.antlers.'.$key, [...array_values($listed), ...$missing]);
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
        // Every application Statamic runs on implements the interface, so the test only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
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

    /**
     * The blueprint of the `schema_objects` collection and the route its
     * `schema_object` fieldtype loads property fields from.
     *
     * The blueprint keeps its handle, `schema_object`, in the collection's
     * `collections.<collection>` namespace. Resolving the collection's blueprints
     * needs the `statamic/cms` patch UAMS-Web/patches-statamic-cms#6 adds.
     */
    private function bootSchemaObject(): void
    {
        Blueprint::addNamespace('collections.'.SchemaObjectsCollection::handle(), __DIR__.'/../resources/collection-blueprints/schema_objects');

        $this->registerCpRoutes(function (): void {
            Route::post('schema-object/replicator-data', SchemaObjectReplicatorDataController::class)
                ->name('schema-object.replicator-data');
        });
    }

    /**
     * The Schema Templates screens under Tools: their permissions, Control Panel
     * routes, shared Inertia props and navigation entry.
     */
    private function bootScreens(): void
    {
        Permission::extend(function (): void {
            Permission::group('schema_templates', 'Schema Templates', function (): void {
                foreach (self::ABILITIES as [$ability, $label]) {
                    Permission::register($ability)->label(__($label));
                }
            });
        });

        foreach (self::ABILITIES as $prop => [$ability]) {
            Inertia::share($prop, fn (): bool => $this->currentUserCan($ability));
        }

        $this->registerCpRoutes(function (): void {
            Route::prefix('schema-templates')->name('schema-templates.')->group(function (): void {
                Route::get('/', [SchemaTemplatesIndexController::class, 'index'])->name('index');
                Route::get('site-defaults/edit', [SchemaSiteDefaultsController::class, 'edit'])->name('site-defaults.edit');
                Route::patch('site-defaults', [SchemaSiteDefaultsController::class, 'update'])->name('site-defaults.update');
                Route::get('section-defaults', [SchemaSectionDefaultsController::class, 'index'])->name('section-defaults.index');
                Route::get('section-defaults/{sectionType}/{sectionHandle}/edit', [SchemaSectionDefaultsController::class, 'edit'])->name('section-defaults.edit');
                Route::patch('section-defaults/{sectionType}/{sectionHandle}', [SchemaSectionDefaultsController::class, 'update'])->name('section-defaults.update');
                Route::get('blueprint-defaults', [SchemaBlueprintDefaultsController::class, 'index'])->name('blueprint-defaults.index');
                Route::get('blueprint-defaults/{sectionType}/{sectionHandle}/{blueprintHandle}/edit', [SchemaBlueprintDefaultsController::class, 'edit'])->name('blueprint-defaults.edit');
                Route::patch('blueprint-defaults/{sectionType}/{sectionHandle}/{blueprintHandle}', [SchemaBlueprintDefaultsController::class, 'update'])->name('blueprint-defaults.update');
                Route::get('json-ld-cache', [SchemaJsonLdCacheController::class, 'index'])->name('json-ld-cache.index');
                Route::post('json-ld-cache/clear', [SchemaJsonLdCacheController::class, 'clear'])->name('json-ld-cache.clear');
                Route::post('json-ld-cache/warm', [SchemaJsonLdCacheController::class, 'warm'])->name('json-ld-cache.warm');
            });
        });

        Nav::extend($this->extendNav(...));
    }

    /**
     * Add Schema Templates to Tools for a user who holds one of its permissions,
     * with a child item for each screen.
     *
     * @param  Navigation  $nav  The Control Panel navigation being built.
     */
    private function extendNav(Navigation $nav): void
    {
        $abilities = array_column(self::ABILITIES, 0);
        if (array_filter($abilities, $this->currentUserCan(...)) === []) {
            return;
        }

        /** @var NavItem $tools */
        $tools = $nav->tools(__('Schema Templates')); // @phpstan-ignore method.notFound

        $children = [];
        foreach ([
            ['Site Defaults', 'schema-templates.site-defaults.edit', 'edit schema site defaults'],
            ['Section Defaults', 'schema-templates.section-defaults.index', 'edit schema section defaults'],
            ['Blueprint Defaults', 'schema-templates.blueprint-defaults.index', 'edit schema blueprint defaults'],
            ['JSON-LD cache', 'schema-templates.json-ld-cache.index', 'manage schema json ld cache'],
        ] as [$label, $route, $ability]) {
            /** @var NavItem $item */
            $item = $nav->item(__($label))->route($route);
            $children[] = $item->can($ability);
        }

        $url = cp_route('schema-templates.index');
        $tools->url(\is_string($url) ? $url : null);
        $tools->icon('programming-script-code');
        $tools->children($children);
    }

    /**
     * Whether the current Control Panel user holds the permission.
     *
     * @param  string  $ability  The permission name.
     * @return bool True for a signed-in user who holds it.
     */
    private function currentUserCan(string $ability): bool
    {
        /** @var Authorizable|null $user */
        $user = User::current();

        return $user?->can($ability) ?? false;
    }
}
