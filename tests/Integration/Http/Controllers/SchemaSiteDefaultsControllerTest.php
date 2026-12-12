<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\CP\PublishForm;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Sites\Site as SiteInstance;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaSiteDefaultsController;
use UAMSWeb\Aether\Schema\Templates\SchemaSiteDefaultsRepository;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withoutVite;

uses(MockeryPHPUnitIntegration::class);

covers(SchemaSiteDefaultsController::class);

beforeEach(function (): void {
    isolateStache();
});

/**
 * `SchemaSiteDefaultsController` shows and saves the Schema Templates defaults of the site selected
 * in the Control Panel.
 *
 * The repository is replaced by a mock, so the real `resources/addons` file is never read or
 * written. The acting user is never saved, so nothing is written to the `users` submodule.
 */
beforeEach(function (): void {
    withoutMiddleware(PreventRequestForgery::class);
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('site-defaults-user');
    $user->email('site-defaults@example.test');
    $user->makeSuper();

    actingAs($user);

    // The entry pickers on the form list this collection
    Collection::make('schema_objects')->save();
});

/**
 * Replace the repository, configured by the caller.
 *
 * @param  Closure(MockInterface): mixed  $expect
 */
function siteDefaultsRepository(Closure $expect): void
{
    app()->instance(SchemaSiteDefaultsRepository::class, Mockery::mock(SchemaSiteDefaultsRepository::class, $expect));
}

/**
 * The URL of a site defaults route.
 */
function siteDefaultsRoute(string $action): string
{
    return mustBeString(cp_route('schema-templates.site-defaults.'.$action), 'the route');
}

/**
 * Select a site whose handle the site object holds as the given value.
 */
function siteDefaultsSelectHandle(mixed $handle): void
{
    Site::setSites(['default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US']]);
    new ReflectionProperty(SiteInstance::class, 'handle')->setValue(mustBe(SiteInstance::class, Site::selected(), 'the selected site'), $handle);
}

it('refuses each page to a user without the permission', function (): void {
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === 'edit schema site defaults' ? false : null);
    siteDefaultsRepository(function (MockInterface $mock): void {
        $mock->expects('get')->never();
        $mock->expects('put')->never();
    });

    getJson(siteDefaultsRoute('edit'))->assertForbidden();
    patchJson(siteDefaultsRoute('update'), ['enabled' => 'true'])->assertForbidden();
});

it("shows the selected site's saved defaults on the form", function (): void {
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('get')->with('default')->andReturns(['enabled' => 'false']));

    $response = getJson(siteDefaultsRoute('edit'));
    $response->assertOk();

    $form = mustBeArray($response->json(), 'the form');

    expect($form['title'] ?? null)->toBe('Schema Templates: Site Defaults')
        ->and($form['icon'] ?? null)->toBe('earth')
        ->and($form['submitUrl'] ?? null)->toBe(siteDefaultsRoute('update'))
        ->and(data_get($form, 'values.enabled'))->toBe('false');
});

it('reads the defaults of a site whose handle is digits, or not set', function (mixed $handle, string $expected): void {
    siteDefaultsSelectHandle($handle);
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('get')->with($expected)->andReturns([]));

    expect(app(SchemaSiteDefaultsController::class)->edit())->toBeInstanceOf(PublishForm::class);
})->with([
    'digits' => [7, '7'],
    'not set' => [null, ''],
]);

it('submits to nowhere when the Control Panel has no routes', function (): void {
    config(['statamic.cp.enabled' => false]);
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->allows('get')->andReturns([]));

    $form = mustBe(PublishForm::class, app(SchemaSiteDefaultsController::class)->edit(), 'the form');

    expect(new ReflectionProperty($form, 'submitUrl')->getValue($form))->toBe('');
});

it('saves the submitted defaults to the selected site, without those left empty', function (): void {
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('put')->with('default', ['enabled' => false]));

    patchJson(siteDefaultsRoute('update'), [
        'enabled' => 'false',
        'webpage_entry' => [],
        'inherit_webpage_entry' => '',
        'not_a_field' => 'dropped',
    ])->assertOk()->assertExactJson(['saved' => true]);
});

it('keeps a value that is set and drops one that is null or empty', function (): void {
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('put')->with('default', ['enabled' => true]));

    patchJson(siteDefaultsRoute('update'), ['enabled' => 'true', 'webpage_entry' => null])->assertOk();
});

it('saves to a site whose handle is digits, or not set', function (mixed $handle, string $expected): void {
    siteDefaultsSelectHandle($handle);
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('put')->with($expected, ['enabled' => true]));

    expect(app(SchemaSiteDefaultsController::class)->update(Request::create('/', 'PATCH', ['enabled' => 'true'])))
        ->toBe(['saved' => true]);
})->with([
    'digits' => [7, '7'],
    'not set' => [null, ''],
]);

it('drops a field submitted empty when the request reaches the controller as is', function (): void {
    // The middleware turns an empty field into null before a request reaches the route
    siteDefaultsRepository(fn (MockInterface $mock) => $mock->expects('put')->with('default', []));

    app(SchemaSiteDefaultsController::class)->update(Request::create('/', 'PATCH', ['enabled' => '']));
});
