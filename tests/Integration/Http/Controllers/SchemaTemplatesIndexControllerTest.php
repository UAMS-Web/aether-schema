<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\User;
use UAMSWeb\Aether\Schema\Http\Controllers\CP\SchemaTemplatesIndexController;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

covers(SchemaTemplatesIndexController::class);

/**
 * `SchemaTemplatesIndexController` renders the Schema Templates tools hub, with one flag per
 * linked area saying whether the current user may open it.
 *
 * The acting user is never saved, so nothing is written to the `users` submodule.
 */
beforeEach(function (): void {
    withoutVite();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('schema-templates-index-user');
    $user->email('schema-templates-index@example.test');
    $user->makeSuper();

    actingAs($user);
});

/**
 * The flag each ability sets on the page.
 *
 * @return array<string, string>
 */
function schemaTemplatesIndexFlags(): array
{
    return [
        'edit schema site defaults' => 'canEditSiteDefaults',
        'edit schema section defaults' => 'canEditSectionDefaults',
        'edit schema blueprint defaults' => 'canEditBlueprintDefaults',
        'manage schema json ld cache' => 'canManageJsonLdCache',
    ];
}

it('shows every area to a user who holds every ability', function (): void {
    get(mustBeString(cp_route('schema-templates.index'), 'the route'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('aether-schema::SchemaTemplatesIndex', false)
            ->where('canEditSiteDefaults', true)
            ->where('canEditSectionDefaults', true)
            ->where('canEditBlueprintDefaults', true)
            ->where('canManageJsonLdCache', true));
});

it('hides only the area whose ability the user lacks', function (string $denied): void {
    Gate::before(fn (mixed $user, string $ability): ?bool => $ability === $denied ? false : null);

    get(mustBeString(cp_route('schema-templates.index'), 'the route'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($denied): AssertableInertia {
            foreach (schemaTemplatesIndexFlags() as $ability => $flag) {
                $page->where($flag, $ability !== $denied);
            }

            return $page;
        });
})->with(array_keys(schemaTemplatesIndexFlags()));

it('shows no area when no user is signed in', function (): void {
    auth()->logout();

    $request = Request::create('/');
    $request->headers->set('X-Inertia', 'true');

    $page = mustBe(JsonResponse::class, app(SchemaTemplatesIndexController::class)->index()->toResponse($request), 'the page')->getData(true);

    expect(data_get($page, 'props'))->toMatchArray(array_fill_keys(array_values(schemaTemplatesIndexFlags()), false));
});
