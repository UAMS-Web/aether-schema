<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\CP\PublishForm;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Statamic\Taxonomies\Taxonomy as StatamicTaxonomy;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSectionDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaSectionDefaultsRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaSectionDefaultsController::class);

beforeEach(function (): void {
    isolateStache();
});

/**
 * The Schema Section Defaults form never locks its inherit fields, and defaults them to "Inherit"
 * whatever the site says.
 *
 * Below a section is the blueprint, whose `enabled` field is never locked: it can turn output on
 * under a disabled site or section, and then the cascade reads the section's inherit fields
 * whenever the blueprint inherits.
 *
 * The controller also lists the collections and taxonomies whose defaults can be edited, and
 * saves a section's form.
 *
 * The site defaults are stubbed, to show that no setting of them changes the form, so the real
 * `resources/addons` file is never read. The acting
 * user is never saved, so nothing is written to the `users` submodule.
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('section-defaults-user');
    $user->email('section-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();

    $section = mustBe(StatamicCollection::class, Collection::make('probe_posts'), 'the collection');
    $section->title('Probe posts');
    $section->save();
});

/**
 * Stub the site's defaults.
 *
 * @param  array<mixed>  $site
 */
function sectionDefaultsSite(array $site): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(
        SchemaSiteDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->allows('get')->with('default')->andReturns($site)
    ));
}

/**
 * The edit form for the probe collection's section defaults, as the data behind the page.
 *
 * @return array<mixed>
 */
function sectionDefaultsForm(string $type = 'collection', string $handle = 'probe_posts'): array
{
    $response = getJson(sectionDefaultsRoute('edit', [$type, $handle]));
    $response->assertOk();

    return mustBeArray($response->json(), 'the form');
}

/**
 * The URL of a section defaults route.
 *
 * @param  array<int, string>  $parameters
 */
function sectionDefaultsRoute(string $action, array $parameters = []): string
{
    return mustBeString(cp_route('schema-templates.section-defaults.'.$action, $parameters), 'the route');
}

/**
 * Save a collection or taxonomy with a title.
 */
function sectionDefaultsSection(string $type, string $handle, mixed $title): void
{
    $section = $type === 'taxonomy'
        ? mustBe(StatamicTaxonomy::class, Taxonomy::make($handle), 'the taxonomy')
        : mustBe(StatamicCollection::class, Collection::make($handle), 'the collection');
    $section->title($title);
    $section->save();
}

/**
 * Whether each inherit field is read-only, and the value each shows.
 *
 * @param  array<mixed>  $form
 * @return list<mixed>
 */
function sectionDefaultsInheritState(array $form): array
{
    $readOnly = [];
    foreach (mustBeArray(data_get($form, 'blueprint.tabs.0.sections.0.fields'), 'the fields') as $field) {
        $field = mustBeArray($field, 'a field');
        $readOnly[mustBeString($field['handle'] ?? null, 'the handle')] = $field['read_only'] ?? null;
    }

    return [
        $readOnly['inherit_webpage_entry'] ?? null,
        $readOnly['inherit_main_content_entry'] ?? null,
        data_get($form, 'values.inherit_webpage_entry'),
        data_get($form, 'values.inherit_main_content_entry'),
    ];
}

it('never locks the inherit fields and defaults them to Inherit, whatever the site and the section have enabled', function (): void {
    $settings = ['unset' => null, "'inherit'" => 'inherit', "'true'" => 'true', 'true' => true, "'false'" => 'false', 'false' => false];

    $unexpected = [];
    foreach (array_diff_key($settings, ["'inherit'" => true]) as $siteName => $site) {
        sectionDefaultsSite($site === null ? [] : ['enabled' => $site]);

        foreach ($settings as $sectionName => $section) {
            (new SchemaSectionDefaultsRepository)->put('probe_posts', 'collection', $section === null ? [] : ['enabled' => $section]);
            $seen = sectionDefaultsInheritState(sectionDefaultsForm());

            if ($seen !== [false, false, 'true', 'true']) {
                $unexpected["site {$siteName}, section {$sectionName}"] = $seen;
            }
        }
    }

    expect($unexpected)->toBe([]);
});

it('shows a saved inherit value as it is saved, and saving the form keeps it', function (array $site, mixed $section, bool $saved): void {
    sectionDefaultsSite($site);
    (new SchemaSectionDefaultsRepository)->put('probe_posts', 'collection', [
        'enabled' => $section,
        'inherit_webpage_entry' => $saved,
        'inherit_main_content_entry' => $saved,
    ]);

    $form = sectionDefaultsForm();
    $shown = $saved ? 'true' : 'false';

    expect(sectionDefaultsInheritState($form))->toBe([false, false, $shown, $shown]);

    // The Control Panel submits the values the form shows (measured in a browser)
    patchJson(mustBeString(cp_route('schema-templates.section-defaults.update', ['collection', 'probe_posts']), 'the route'), mustBeArray(data_get($form, 'values'), 'the values'))
        ->assertOk();

    expect((new SchemaSectionDefaultsRepository)->get('probe_posts', 'collection'))->toMatchArray([
        'inherit_webpage_entry' => $saved,
        'inherit_main_content_entry' => $saved,
    ]);
})->with([
    'Inherit saved, site disabled, section inherits' => [['enabled' => false], 'inherit', true],
    'Inherit saved, site disabled, section disabled' => [['enabled' => false], false, true],
    'Inherit saved, site enabled' => [['enabled' => true], 'inherit', true],
    'off saved, site disabled' => [['enabled' => false], 'inherit', false],
    'off saved, site enabled' => [['enabled' => true], 'inherit', false],
]);

it('shows the section as inheriting the site when nothing is saved, and the saved setting otherwise', function (): void {
    sectionDefaultsSite(['enabled' => false]);

    expect(data_get(sectionDefaultsForm(), 'values'))->toBe([
        'enabled' => 'inherit',
        'inherit_webpage_entry' => 'true',
        'webpage_entry' => [],
        'inherit_main_content_entry' => 'true',
        'main_content_entry' => [],
    ]);

    (new SchemaSectionDefaultsRepository)->put('probe_posts', 'collection', ['enabled' => false]);

    expect(data_get(sectionDefaultsForm(), 'values.enabled'))->toBe('false');
});

it('lists every collection and taxonomy', function (): void {
    $videos = mustBe(StatamicCollection::class, Collection::make('probe_videos'), 'the collection');
    $videos->title('Probe videos');
    $videos->icon('video');
    $videos->save();
    sectionDefaultsSection('taxonomy', 'probe_topics', 'Probe topics');

    get(sectionDefaultsRoute('index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('aether-schema::SchemaTemplatesSectionDefaultsIndex', false)
            ->where('collections', [
                ['title' => 'Schema_objects', 'handle' => 'schema_objects', 'icon' => 'collections', 'type' => 'collection'],
                ['title' => 'Probe posts', 'handle' => 'probe_posts', 'icon' => 'collections', 'type' => 'collection'],
                ['title' => 'Probe videos', 'handle' => 'probe_videos', 'icon' => 'video', 'type' => 'collection'],
            ])
            ->where('taxonomies', [
                ['title' => 'Probe topics', 'handle' => 'probe_topics', 'icon' => 'taxonomies', 'type' => 'taxonomy'],
            ]));
});

it('refuses each page to a user without the permission', function (): void {
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === 'edit schema section defaults' ? false : null);
    app()->instance(SchemaSectionDefaultsRepository::class, Mockery::mock(
        SchemaSectionDefaultsRepository::class,
        function (MockInterface $mock): void {
            $mock->expects('get')->never();
            $mock->expects('put')->never();
        }
    ));

    getJson(sectionDefaultsRoute('index'))->assertForbidden();
    getJson(sectionDefaultsRoute('edit', ['collection', 'probe_posts']))->assertForbidden();

    patchJson(sectionDefaultsRoute('update', ['collection', 'probe_posts']), ['enabled' => 'true'])->assertForbidden();
});

it("names a collection's or a taxonomy's form by its title", function (string $type): void {
    sectionDefaultsSection('taxonomy', 'probe_posts', 'The taxonomy');
    (new SchemaSectionDefaultsRepository)->put('probe_posts', 'taxonomy', ['enabled' => true]);

    $form = sectionDefaultsForm($type);

    expect($form['title'] ?? null)->toBe(($type === 'collection' ? 'Probe posts' : 'The taxonomy').': Schema Section Defaults')
        ->and($form['icon'] ?? null)->toBe('folder')
        ->and($form['submitUrl'] ?? null)->toBe(sectionDefaultsRoute('update', [$type, 'probe_posts']))
        ->and(data_get($form, 'values.enabled'))->toBe($type === 'collection' ? 'inherit' : 'true');
})->with(['collection', 'taxonomy']);

it('names the form by handle when there is no section, or its title is not text', function (): void {
    expect(sectionDefaultsForm('collection', 'probe_none')['title'] ?? null)->toBe('probe_none: Schema Section Defaults')
        ->and(sectionDefaultsForm('taxonomy', 'probe_none')['title'] ?? null)->toBe('probe_none: Schema Section Defaults');

    sectionDefaultsSection('collection', 'probe_posts', ['not' => 'text']);

    expect(sectionDefaultsForm()['title'] ?? null)->toBe('probe_posts: Schema Section Defaults');
});

it('shows a section title that is a number', function (): void {
    sectionDefaultsSection('collection', 'probe_posts', 12);

    expect(sectionDefaultsForm()['title'] ?? null)->toBe('12: Schema Section Defaults');
});

it('submits to nowhere when the Control Panel has no routes', function (): void {
    config(['statamic.cp.enabled' => false]);

    $form = mustBe(PublishForm::class, app(SchemaSectionDefaultsController::class)->edit('collection', 'probe_posts'), 'the form');

    expect(new ReflectionProperty($form, 'submitUrl')->getValue($form))->toBe('');
});

it('saves the submitted defaults to the named section, without those left empty', function (string $type): void {
    // The repository drops empty values too, so it is replaced here to read what the controller passes it
    app()->instance(SchemaSectionDefaultsRepository::class, Mockery::mock(
        SchemaSectionDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->expects('put')->with('probe_posts', $type, [
            'enabled' => false,
            'inherit_webpage_entry' => false,
            'webpage_entry' => 'entry-one',
        ])
    ));

    patchJson(sectionDefaultsRoute('update', [$type, 'probe_posts']), [
        'enabled' => 'false',
        'inherit_webpage_entry' => 'false',
        'webpage_entry' => ['entry-one'],
        'inherit_main_content_entry' => null,
        'main_content_entry' => [],
        'not_a_field' => 'dropped',
    ])->assertOk()->assertExactJson(['saved' => true]);
})->with(['collection', 'taxonomy']);

it('writes the saved defaults to the named section only', function (string $type): void {
    sectionDefaultsSection('taxonomy', 'probe_posts', 'The taxonomy');

    patchJson(sectionDefaultsRoute('update', [$type, 'probe_posts']), ['enabled' => 'false'])->assertOk();

    $repository = new SchemaSectionDefaultsRepository;

    expect($repository->get('probe_posts', $type))->toBe(['enabled' => false])
        ->and($repository->get('probe_posts', $type === 'collection' ? 'taxonomy' : 'collection'))->toBe([]);
})->with(['collection', 'taxonomy']);

it('drops a field submitted empty when the request reaches the controller as is', function (): void {
    // The middleware turns an empty field into null before a request reaches the route, and the
    // repository drops empty values too, so it is replaced here to read what the controller passes it
    app()->instance(SchemaSectionDefaultsRepository::class, Mockery::mock(
        SchemaSectionDefaultsRepository::class,
        fn (MockInterface $mock) => $mock->expects('put')->with('probe_posts', 'collection', ['enabled' => true])
    ));

    $saved = app(SchemaSectionDefaultsController::class)->update('collection', 'probe_posts', Request::create('/', 'PATCH', ['enabled' => 'true', 'inherit_webpage_entry' => '']));

    expect($saved)->toBe(['saved' => true]);
});
