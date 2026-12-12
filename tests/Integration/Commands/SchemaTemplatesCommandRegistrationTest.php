<?php

declare(strict_types=1);

// cspell:ignore Bootstrappers (Laravel's `forgetBootstrappers()`)

use Illuminate\Console\Application as Artisan;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\Facades\CP\Nav;
use UAMSWeb\Aether\Schema\ServiceProvider;

// A host's Control Panel runs these commands from a web request, where Statamic
// does not register an add-on's commands itself.
it('registers the commands outside the console', function (): void {
    $application = app();
    new ReflectionProperty($application, 'isRunningInConsole')->setValue($application, false);
    Artisan::forgetBootstrappers();
    // Statamic's test case stubs the navigation, which booting the add-on extends
    Nav::swap(new Navigation);

    $provider = $application->getProvider(ServiceProvider::class);
    if (! $provider instanceof ServiceProvider) {
        throw new RuntimeException('The add-on provider is not registered.');
    }
    $provider->bootAddon();

    $artisan = new Artisan($application, app('events'), $application->version());

    expect($artisan->has('schema-templates:warm-json-ld-cache'))->toBeTrue()
        ->and($artisan->has('schema-templates:clear-json-ld-cache'))->toBeTrue();
});
