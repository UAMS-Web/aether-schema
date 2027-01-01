<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Fieldset;
use Statamic\Fields\FieldRepository;
use Statamic\Fields\Fieldset as StatamicFieldset;
use UAMSWeb\Aether\Schema\Http\Middleware\KeepReferencedFields;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;

covers(KeepReferencedFields::class, SchemaFieldRepository::class);

beforeEach(function (): void {
    $this->fieldsets = storage_path('framework/testing/referenced-fields-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->fieldsets);
    Fieldset::setDirectory($this->fieldsets);
    referencedFieldsSave('Before');
});

afterEach(function (): void {
    File::deleteDirectory($this->fieldsets);
});

/**
 * Save the probe fieldset with its one field under the given label.
 */
function referencedFieldsSave(string $label): void
{
    $fieldset = new StatamicFieldset;
    $fieldset->setHandle('probe');
    $fieldset->setContents([
        'fields' => [['handle' => 'name', 'field' => ['type' => 'text', 'display' => $label]]],
    ]);
    $fieldset->save();
}

/**
 * The label a caller gets for the referenced field.
 */
function referencedFieldLabel(): ?string
{
    $display = app(FieldRepository::class)->find('probe.name')?->display();

    return is_string($display) ? $display : null;
}

/**
 * Change the fieldset without Statamic's events, so only a fresh read sees it.
 */
function referencedFieldsChangeSilently(string $label): void
{
    Fieldset::findOrFail('probe')->setContents([
        'fields' => [['handle' => 'name', 'field' => ['type' => 'text', 'display' => $label]]],
    ]);
}

/**
 * Run one request of the given method through the middleware.
 *
 * @param  Closure(): void  $page
 */
function referencedFieldsRequest(string $method, Closure $page): void
{
    $request = Request::create('/referenced-fields-probe', $method);
    app()->instance('request', $request);

    (new KeepReferencedFields)->handle($request, function () use ($page): Response {
        $page();

        return new Response('page');
    });
}

it('reads a referenced field once on a frontend page request', function (string $method): void {
    referencedFieldsRequest($method, function (): void {
        expect(referencedFieldLabel())->toBe('Before');
        referencedFieldsChangeSilently('After');
        expect(referencedFieldLabel())->toBe('Before');
    });
})->with(['GET', 'HEAD']);

it('reads fieldsets as before on a request that can write', function (): void {
    referencedFieldsRequest('POST', function (): void {
        expect(referencedFieldLabel())->toBe('Before');
        referencedFieldsChangeSilently('After');
        expect(referencedFieldLabel())->toBe('After');
    });
});

it('reads fieldsets as before once the request is over', function (): void {
    referencedFieldsRequest('GET', function (): void {
        referencedFieldLabel();
    });
    referencedFieldsChangeSilently('After');

    expect(referencedFieldLabel())->toBe('After');
});

it('ends its cache when the page throws', function (): void {
    expect(fn () => referencedFieldsRequest('GET', function (): void {
        referencedFieldLabel();

        throw new RuntimeException('broken page');
    }))->toThrow(RuntimeException::class);
    referencedFieldsChangeSilently('After');

    expect(referencedFieldLabel())->toBe('After');
});

it('serves a saved fieldset at once, within the same request', function (): void {
    referencedFieldsRequest('GET', function (): void {
        expect(referencedFieldLabel())->toBe('Before');
        referencedFieldsSave('Saved');
        expect(referencedFieldLabel())->toBe('Saved');
        // The cache is still in use after it is emptied
        referencedFieldsChangeSilently('After');
        expect(referencedFieldLabel())->toBe('Saved');
    });
});

it('drops a deleted fieldset at once, within the same request', function (): void {
    referencedFieldsRequest('GET', function (): void {
        expect(referencedFieldLabel())->toBe('Before');
        Fieldset::findOrFail('probe')->delete();
        expect(referencedFieldLabel())->toBeNull();
    });
});

it('starts no cache when a fieldset is saved outside a request cache', function (): void {
    referencedFieldsSave('Saved');
    expect(referencedFieldLabel())->toBe('Saved');
    referencedFieldsChangeSilently('After');

    expect(referencedFieldLabel())->toBe('After');
});

it('runs on frontend routes and not on Control Panel routes', function (): void {
    $router = app('router');
    $middleware = static fn (string $uri): array => $router->gatherRouteMiddleware(
        $router->getRoutes()->match(Request::create($uri))
    );

    expect($middleware('/referenced-fields-probe'))->toContain(KeepReferencedFields::class)
        ->and($middleware('/cp/dashboard'))->not->toContain(KeepReferencedFields::class);
});
