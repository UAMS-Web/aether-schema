<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\CP\PublishForm;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Fields\Field;
use Statamic\Sites\Site as SiteInstance;
use Statamic\Taxonomies\Taxonomy as StatamicTaxonomy;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaBlueprintDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaBlueprintDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaBlueprintDefaultsController::class);

beforeEach(function (): void {
    isolateStache();
});

/**
 * `SchemaBlueprintDefaultsController` lists the collections and taxonomies whose blueprints
 * can hold Schema Templates defaults, and shows and saves one blueprint's defaults
 *.
 *
 * The site and section defaults are stubbed, so the real `resources/addons` file is never
 * read. The acting user is never saved, so nothing is written to the `users` submodule.
 *
 * The inherit fields are never read-only, and they default to "Inherit" whatever the site and
 * the section say: the blueprint's own
 * `enabled`, on this form and never locked, can turn output on, and then the cascade reads them.
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('blueprint-defaults-user');
    $user->email('blueprint-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();

    blueprintDefaultsStub();
});

/**
 * Stub the site's and the section's defaults, expecting the site handle they are read for.
 *
 * @param  array<mixed>  $site
 * @param  array<mixed>  $section
 */
function blueprintDefaultsStub(array $site = [], array $section = [], string $siteHandle = 'default'): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(
        SchemaSiteDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->with($siteHandle)->andReturns($site)
    ));
    app()->instance(SchemaSectionDefaultsRepository::class, Mockery::mock(
        SchemaSectionDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->andReturnUsing(
            fn (string $handle, string $type): array => str_starts_with($handle, 'probe_') && in_array($type, ['collection', 'taxonomy'], true) ? $section : []
        )
    ));
}

/**
 * Save a collection or taxonomy with a title.
 */
function blueprintDefaultsSection(string $type, string $handle, mixed $title): void
{
    $section = $type === 'taxonomy'
        ? mustBe(StatamicTaxonomy::class, Taxonomy::make($handle), 'the taxonomy')
        : mustBe(StatamicCollection::class, Collection::make($handle), 'the collection');
    $section->title($title);
    $section->save();
}

/**
 * Save a blueprint for a section.
 */
function blueprintDefaultsBlueprint(string $namespace, string $handle, mixed $title): void
{
    $blueprint = mustBe(FieldsBlueprint::class, Blueprint::make($handle), 'the blueprint');
    $blueprint->setNamespace($namespace);
    $blueprint->setContents(['title' => $title]);
    $blueprint->save();
}

/**
 * The URL of a blueprint defaults route.
 *
 * @param  array<int, string>  $parameters
 */
function blueprintDefaultsRoute(string $action, array $parameters = []): string
{
    return mustBeString(cp_route('schema-templates.blueprint-defaults.'.$action, $parameters), 'the route');
}

/**
 * The edit form for a section's blueprint, as the data behind the page.
 *
 * @return array<mixed>
 */
function blueprintDefaultsForm(string $type = 'collection', string $section = 'probe_posts', string $blueprint = 'article'): array
{
    $response = getJson(blueprintDefaultsRoute('edit', [$type, $section, $blueprint]));
    $response->assertOk();

    return mustBeArray($response->json(), 'the form');
}

/**
 * One setting of each field on the form, by field handle.
 *
 * @param  array<mixed>  $form
 * @return array<string, mixed>
 */
function blueprintDefaultsFieldSetting(array $form, string $setting): array
{
    $settings = [];
    foreach (mustBeArray(data_get($form, 'blueprint.tabs.0.sections.0.fields'), 'the fields') as $field) {
        $field = mustBeArray($field, 'a field');
        $settings[mustBeString($field['handle'] ?? null, 'the handle')] = $field[$setting] ?? null;
    }

    return $settings;
}

/**
 * Refuse one ability to a super user, who passes every other Control Panel gate.
 */
function blueprintDefaultsDeny(string $denied): void
{
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === $denied ? false : null);
}

it('lists the collections and taxonomies that have blueprints, with each blueprint', function (): void {
    // Neither of these has a blueprint, and each comes before a section that does
    blueprintDefaultsSection('collection', 'a_bare_collection', 'Bare');
    blueprintDefaultsSection('taxonomy', 'a_bare_taxonomy', 'Bare');

    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');
    blueprintDefaultsSection('collection', 'probe_videos', 'Probe videos');
    blueprintDefaultsSection('taxonomy', 'probe_topics', 'Probe topics');
    $videos = mustBe(StatamicCollection::class, Collection::find('probe_videos'), 'the collection');
    $videos->icon('video');
    $videos->save();

    blueprintDefaultsBlueprint('collections.probe_posts', 'article', 'Article');
    blueprintDefaultsBlueprint('collections.probe_posts', 'notice', 'Notice');
    blueprintDefaultsBlueprint('collections.probe_videos', 'clip', 'Clip');
    blueprintDefaultsBlueprint('taxonomies.probe_topics', 'topic', 'Topic');

    get(blueprintDefaultsRoute('index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('aether-schema::SchemaTemplatesBlueprintDefaultsIndex', false)
            ->where('collections', [
                // The `schema_objects` blueprint the add-on serves
                [
                    'title' => 'Schema_objects',
                    'handle' => 'schema_objects',
                    'icon' => 'collections',
                    'type' => 'collection',
                    'blueprints' => [['handle' => 'schema_object', 'title' => 'Schema Object']],
                ],
                [
                    'title' => 'Probe posts',
                    'handle' => 'probe_posts',
                    'icon' => 'collections',
                    'type' => 'collection',
                    'blueprints' => [['handle' => 'article', 'title' => 'Article'], ['handle' => 'notice', 'title' => 'Notice']],
                ],
                [
                    'title' => 'Probe videos',
                    'handle' => 'probe_videos',
                    'icon' => 'video',
                    'type' => 'collection',
                    'blueprints' => [['handle' => 'clip', 'title' => 'Clip']],
                ],
            ])
            ->where('taxonomies', [
                [
                    'title' => 'Probe topics',
                    'handle' => 'probe_topics',
                    'icon' => 'taxonomies',
                    'type' => 'taxonomy',
                    'blueprints' => [['handle' => 'topic', 'title' => 'Topic']],
                ],
            ])
            ->etc());
});

it('refuses each page to a user without the permission', function (): void {
    blueprintDefaultsDeny('edit schema blueprint defaults');
    app()->instance(SchemaBlueprintDefaultsRepository::class, Mockery::mock(
        SchemaBlueprintDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->expects('put')->never()
    ));

    getJson(blueprintDefaultsRoute('index'))->assertForbidden();
    getJson(blueprintDefaultsRoute('edit', ['collection', 'probe_posts', 'article']))->assertForbidden();

    patchJson(blueprintDefaultsRoute('update', ['collection', 'probe_posts', 'article']), ['enabled' => 'true'])->assertForbidden();
});

it("shows the form for a collection's or a taxonomy's blueprint", function (string $type, string $namespace): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'The collection');
    blueprintDefaultsSection('taxonomy', 'probe_posts', 'The taxonomy');
    blueprintDefaultsBlueprint('collections.probe_posts', 'article', 'The collections blueprint');
    blueprintDefaultsBlueprint('taxonomies.probe_posts', 'article', 'The taxonomies blueprint');

    $form = blueprintDefaultsForm($type);

    expect($form['title'] ?? null)->toBe(sprintf("The %s \u{203A} The %s blueprint: Schema Blueprint Defaults", $type, $namespace))
        ->and($form['icon'] ?? null)->toBe('blueprints')
        ->and($form['submitUrl'] ?? null)->toBe(blueprintDefaultsRoute('update', [$type, 'probe_posts', 'article']))
        ->and($form['submitMethod'] ?? null)->toBe('PATCH')
        ->and(array_keys(blueprintDefaultsFieldSetting($form, 'handle')))->toBe([
            'enabled', 'inherit_webpage_entry', 'webpage_entry', 'inherit_main_content_entry', 'main_content_entry',
        ]);
})->with([
    ['collection', 'collections'],
    ['taxonomy', 'taxonomies'],
]);

it('names the section and the blueprint by handle when there is none, or its title is not text', function (): void {
    expect(blueprintDefaultsForm('collection', 'probe_none', 'nothing')['title'] ?? null)
        ->toBe("probe_none \u{203A} nothing: Schema Blueprint Defaults")
        ->and(blueprintDefaultsForm('taxonomy', 'probe_none', 'nothing')['title'] ?? null)
        ->toBe("probe_none \u{203A} nothing: Schema Blueprint Defaults");

    blueprintDefaultsSection('collection', 'probe_posts', ['not' => 'text']);
    blueprintDefaultsBlueprint('collections.probe_posts', 'article', ['not' => 'text']);

    expect(blueprintDefaultsForm()['title'] ?? null)
        ->toBe("probe_posts \u{203A} article: Schema Blueprint Defaults");
});

it('shows a section or blueprint title that is a number', function (): void {
    blueprintDefaultsSection('collection', 'probe_posts', 12);
    blueprintDefaultsBlueprint('collections.probe_posts', 'article', 34);

    expect(blueprintDefaultsForm()['title'] ?? null)->toBe("12 \u{203A} 34: Schema Blueprint Defaults");
});

it('shows the saved defaults, and otherwise inherits', function (): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');

    expect(blueprintDefaultsForm()['values'] ?? null)->toBe([
        'enabled' => 'inherit',
        'inherit_webpage_entry' => 'true',
        'webpage_entry' => [],
        'inherit_main_content_entry' => 'true',
        'main_content_entry' => [],
    ]);

    (new SchemaBlueprintDefaultsRepository)->put('probe_posts', 'article', 'collection', [
        'enabled' => false,
        'inherit_webpage_entry' => false,
        'webpage_entry' => 'entry-one',
    ]);

    expect(blueprintDefaultsForm()['values'] ?? null)->toBe([
        'enabled' => 'false',
        'inherit_webpage_entry' => 'false',
        'webpage_entry' => ['entry-one'],
        'inherit_main_content_entry' => 'true',
        'main_content_entry' => [],
    ])
        // Another blueprint, or the taxonomy of the same name, has defaults of its own
        ->and(data_get(blueprintDefaultsForm('collection', 'probe_posts', 'other'), 'values.enabled'))->toBe('inherit')
        ->and(data_get(blueprintDefaultsForm('taxonomy'), 'values.enabled'))->toBe('inherit');
});

it('never locks the inherit fields, and defaults them to Inherit, whether the site and the section are enabled or not', function (array $site, array $section): void {
    blueprintDefaultsStub($site, $section);
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');

    $form = blueprintDefaultsForm();
    $readOnly = blueprintDefaultsFieldSetting($form, 'read_only');

    expect($readOnly['inherit_webpage_entry'] ?? null)->toBeFalse()
        ->and($readOnly['inherit_main_content_entry'] ?? null)->toBeFalse()
        ->and(data_get($form, 'values.inherit_webpage_entry'))->toBe('true')
        ->and(data_get($form, 'values.inherit_main_content_entry'))->toBe('true');
})->with([
    'nothing set' => [[], []],
    'site disabled, section unset' => [['enabled' => 'false'], []],
    'site disabled as a boolean, section unset' => [['enabled' => false], []],
    'site enabled, section unset' => [['enabled' => 'true'], []],
    'site enabled as a boolean, section unset' => [['enabled' => true], []],
    'site disabled, section inherits' => [['enabled' => 'false'], ['enabled' => 'inherit']],
    'site disabled as a boolean, section inherits' => [['enabled' => false], ['enabled' => 'inherit']],
    'site enabled, section inherits' => [['enabled' => 'true'], ['enabled' => 'inherit']],
    'site enabled as a boolean, section inherits' => [['enabled' => true], ['enabled' => 'inherit']],
    'site unset, section inherits' => [[], ['enabled' => 'inherit']],
    'site disabled, section enabled' => [['enabled' => 'false'], ['enabled' => 'true']],
    'site disabled, section enabled as a boolean' => [['enabled' => 'false'], ['enabled' => true]],
    'site disabled as a boolean, section enabled as a boolean' => [['enabled' => false], ['enabled' => true]],
    'site enabled, section disabled' => [['enabled' => 'true'], ['enabled' => 'false']],
    'site enabled, section disabled as a boolean' => [['enabled' => 'true'], ['enabled' => false]],
    'site unset, section disabled' => [[], ['enabled' => 'false']],
    'site unset, section disabled as a boolean' => [[], ['enabled' => false]],
]);

it("defaults to Inherit whatever the section's own form saves", function (string $type, string $enabled, bool $disabled): void {
    blueprintDefaultsStub(['enabled' => ! $disabled]);
    app()->forgetInstance(SchemaSectionDefaultsRepository::class);
    blueprintDefaultsSection($type, 'probe_posts', 'Probe posts');

    patchJson(mustBeString(cp_route('schema-templates.section-defaults.update', [$type, 'probe_posts']), 'the route'), ['enabled' => $enabled])
        ->assertOk();

    // The form stores a boolean, where the other setting is a string
    expect((new SchemaSectionDefaultsRepository)->get('probe_posts', $type)['enabled'] ?? null)->toBe(! $disabled);

    $form = blueprintDefaultsForm($type);
    $readOnly = blueprintDefaultsFieldSetting($form, 'read_only');

    expect($readOnly['inherit_webpage_entry'] ?? null)->toBeFalse()
        ->and($readOnly['inherit_main_content_entry'] ?? null)->toBeFalse()
        ->and(data_get($form, 'values.inherit_webpage_entry'))->toBe('true')
        ->and(data_get($form, 'values.inherit_main_content_entry'))->toBe('true');
})->with([
    'collection disabled' => ['collection', 'false', true],
    'collection enabled' => ['collection', 'true', false],
    'taxonomy disabled' => ['taxonomy', 'false', true],
    'taxonomy enabled' => ['taxonomy', 'true', false],
]);

it('never locks the inherit fields and defaults them to Inherit, whatever the site, the section and the blueprint have enabled', function (): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');
    $settings = ['unset' => null, "'inherit'" => 'inherit', "'true'" => 'true', 'true' => true, "'false'" => 'false', 'false' => false];

    $unexpected = [];
    foreach (array_diff_key($settings, ["'inherit'" => true]) as $siteName => $site) {
        foreach ($settings as $sectionName => $section) {
            blueprintDefaultsStub($site === null ? [] : ['enabled' => $site], $section === null ? [] : ['enabled' => $section]);

            foreach ($settings as $blueprintName => $blueprint) {
                (new SchemaBlueprintDefaultsRepository)->put('probe_posts', 'article', 'collection', $blueprint === null ? [] : ['enabled' => $blueprint]);
                $form = blueprintDefaultsForm();
                $readOnly = blueprintDefaultsFieldSetting($form, 'read_only');
                $seen = [$readOnly['inherit_webpage_entry'] ?? null, $readOnly['inherit_main_content_entry'] ?? null, data_get($form, 'values.inherit_webpage_entry'), data_get($form, 'values.inherit_main_content_entry')];

                if ($seen !== [false, false, 'true', 'true']) {
                    $unexpected["site {$siteName}, section {$sectionName}, blueprint {$blueprintName}"] = $seen;
                }
            }
        }
    }

    expect($unexpected)->toBe([]);
});

it('shows a saved inherit value as it is saved, and saving the form keeps it', function (array $site, array $section, bool $saved): void {
    blueprintDefaultsStub($site, $section);
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');
    (new SchemaBlueprintDefaultsRepository)->put('probe_posts', 'article', 'collection', [
        'enabled' => 'inherit',
        'inherit_webpage_entry' => $saved,
        'inherit_main_content_entry' => $saved,
    ]);

    $form = blueprintDefaultsForm();
    $readOnly = blueprintDefaultsFieldSetting($form, 'read_only');

    expect(data_get($form, 'values.inherit_webpage_entry'))->toBe($saved ? 'true' : 'false')
        ->and(data_get($form, 'values.inherit_main_content_entry'))->toBe($saved ? 'true' : 'false')
        ->and($readOnly['inherit_webpage_entry'] ?? null)->toBeFalse();

    // The Control Panel submits the values the form shows (measured in a browser)
    patchJson(blueprintDefaultsRoute('update', ['collection', 'probe_posts', 'article']), mustBeArray(data_get($form, 'values'), 'the values'))->assertOk();

    expect((new SchemaBlueprintDefaultsRepository)->get('probe_posts', 'article'))->toBe([
        'enabled' => 'inherit',
        'inherit_webpage_entry' => $saved,
        'inherit_main_content_entry' => $saved,
    ]);
})->with([
    'Inherit saved, section disabled' => [['enabled' => 'true'], ['enabled' => false], true],
    'Inherit saved, site disabled and section inherits' => [['enabled' => false], ['enabled' => 'inherit'], true],
    'Inherit saved, section enabled' => [['enabled' => 'true'], ['enabled' => true], true],
    'off saved, section disabled' => [['enabled' => 'true'], ['enabled' => false], false],
    'off saved, section enabled' => [['enabled' => 'true'], ['enabled' => true], false],
]);

it("defaults to Inherit whatever the selected site's defaults say", function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        '7' => ['name' => 'Seven', 'url' => '/seven/', 'locale' => 'en_US'],
    ]);
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');

    // A handle that is digits is an integer by the time the site holds it
    Site::setSelected('7');
    blueprintDefaultsStub(['enabled' => 'false'], ['enabled' => 'inherit'], '7');

    expect(data_get(blueprintDefaultsForm(), 'values.inherit_webpage_entry'))->toBe('true');
});

it('saves the submitted defaults to the section, without those left empty', function (string $type): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');
    blueprintDefaultsSection('taxonomy', 'probe_posts', 'Probe posts');

    patchJson(blueprintDefaultsRoute('update', [$type, 'probe_posts', 'article']), [
        'enabled' => 'inherit',
        'inherit_webpage_entry' => 'false',
        'webpage_entry' => ['entry-one'],
        'inherit_main_content_entry' => '',
        'main_content_entry' => [],
        'not_a_field' => 'dropped',
    ])->assertOk()->assertExactJson(['saved' => true]);

    $repository = new SchemaBlueprintDefaultsRepository;

    expect($repository->get('probe_posts', 'article', $type))->toBe([
        'enabled' => 'inherit',
        'inherit_webpage_entry' => false,
        'webpage_entry' => 'entry-one',
    ])
        // Only the named section and blueprint are written
        ->and($repository->get('probe_posts', 'article', $type === 'collection' ? 'taxonomy' : 'collection'))->toBe([])
        ->and($repository->get('probe_posts', 'other', $type))->toBe([]);
})->with(['collection', 'taxonomy']);

it('saves the same whether the section is disabled or not', function (array $section): void {
    blueprintDefaultsStub([], $section);
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');

    patchJson(blueprintDefaultsRoute('update', ['collection', 'probe_posts', 'article']), [
        'enabled' => 'true',
        'inherit_webpage_entry' => 'true',
        'inherit_main_content_entry' => null,
    ])->assertOk();

    expect((new SchemaBlueprintDefaultsRepository)->get('probe_posts', 'article'))->toBe([
        'enabled' => true,
        'inherit_webpage_entry' => true,
    ]);
})->with([
    'enabled' => [['enabled' => 'true']],
    'disabled' => [['enabled' => 'false']],
]);

it('saves nothing when every field is left empty', function (): void {
    blueprintDefaultsSection('collection', 'probe_posts', 'Probe posts');
    (new SchemaBlueprintDefaultsRepository)->put('probe_posts', 'article', 'collection', ['enabled' => true]);

    patchJson(blueprintDefaultsRoute('update', ['collection', 'probe_posts', 'article']), [])->assertOk();

    expect((new SchemaBlueprintDefaultsRepository)->get('probe_posts', 'article'))->toBe([]);
});

it('lists the blueprints of a section whose handle is not set', function (): void {
    $collection = (new StatamicCollection)->title('No handle');
    $taxonomy = (new StatamicTaxonomy)->title('No handle');
    Collection::shouldReceive('all')->andReturn(collect([$collection]));
    Taxonomy::shouldReceive('all')->andReturn(collect([$taxonomy]));
    // The base test case clears the Stache as it tears down, which reads these
    Collection::shouldReceive('handles')->andReturn(collect());
    Taxonomy::shouldReceive('handles')->andReturn(collect());

    // Without a handle, the blueprints looked up are those of the namespace itself
    blueprintDefaultsBlueprint('collections', 'article', 'Article');
    blueprintDefaultsBlueprint('taxonomies', 'topic', 'Topic');

    $page = Request::create('/');
    $page->headers->set('X-Inertia', 'true');

    $props = mustBe(JsonResponse::class, app(SchemaBlueprintDefaultsController::class)->index()->toResponse($page), 'the page')->getData(true);

    expect(data_get($props, 'props.collections.0.blueprints.0.handle'))->toBe('article')
        ->and(data_get($props, 'props.taxonomies.0.blueprints.0.handle'))->toBe('topic');
});

it('builds the form when the selected site has no handle', function (): void {
    blueprintDefaultsStub(['enabled' => 'false'], ['enabled' => 'inherit'], '');
    Site::setSites(['default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US']]);
    new ReflectionProperty(SiteInstance::class, 'handle')->setValue(mustBe(SiteInstance::class, Site::selected(), 'the selected site'), null);

    $form = mustBe(PublishForm::class, app(SchemaBlueprintDefaultsController::class)->edit('collection', 'probe_none', 'article'), 'the form');
    $blueprint = mustBe(FieldsBlueprint::class, new ReflectionProperty($form, 'blueprint')->getValue($form), 'the blueprint');

    $field = mustBe(Field::class, $blueprint->field('inherit_webpage_entry'), 'the field');

    expect($field->get('default'))->toBe('true')
        // The field's own config sets no read_only at all
        ->and($field->get('read_only'))->toBeNull();
});

it('submits to nowhere when the Control Panel has no routes', function (): void {
    config(['statamic.cp.enabled' => false]);

    $form = mustBe(PublishForm::class, app(SchemaBlueprintDefaultsController::class)->edit('collection', 'probe_none', 'article'), 'the form');

    expect(new ReflectionProperty($form, 'submitUrl')->getValue($form))->toBe('');
});
