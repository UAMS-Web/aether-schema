<?php

declare(strict_types=1);

// cspell:ignore Uncacheable

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Mockery\MockInterface;
use Statamic\Events\FieldsetDeleted;
use Statamic\Events\FieldsetReset;
use Statamic\Events\FieldsetSaved;
use Statamic\Facades\Addon;
use Statamic\Facades\Antlers;
use Statamic\Fields\FieldRepository;
use Statamic\Fields\Fieldset;
use UAMSWeb\Aether\Schema\Http\Middleware\KeepReferencedFields;
use UAMSWeb\Aether\Schema\Http\Middleware\MarkIncompleteSchemaUncacheable;
use UAMSWeb\Aether\Schema\Mergers\IdentifierMergerRegistry;
use UAMSWeb\Aether\Schema\ServiceProvider;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */
it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-schema');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-schema-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/aether-schema.php')])
        ->and(array_values($paths))->toBe([config_path('aether-schema.php')]);
});

it('publishes each config file to the app under its own tag', function (string $tag, string $file): void {
    $paths = ServiceProvider::pathsToPublish(null, $tag);

    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/'.$file)])
        ->and(array_values($paths))->toBe([config_path($file)]);
})->with([
    'schema templates' => ['aether-schema-templates-config', 'schema_templates.php'],
    'schema object' => ['aether-schema-object-config', 'schema_object.php'],
]);

it('puts the incomplete-page guard inside the Statamic web group', function (): void {
    expect(app('router')->getMiddlewareGroups()['statamic.web'] ?? [])->toContain(MarkIncompleteSchemaUncacheable::class);
});

it('keeps referenced fields inside the Statamic web group', function (): void {
    expect(app('router')->getMiddlewareGroups()['statamic.web'] ?? [])->toContain(KeepReferencedFields::class);
});

it('empties the referenced fields when a fieldset changes', function (string $event): void {
    app()->instance('request', Request::create('/'));
    /** @var FieldRepository&MockInterface $inner */
    $inner = Mockery::mock(FieldRepository::class);
    $inner->shouldReceive('find')->twice()->with('set.field')->andReturnNull();
    $repository = new SchemaFieldRepository($inner);
    $render = SchemaFieldRepository::beginRender();

    // Read once and keep it, then read again after the event
    $repository->find('set.field');
    $repository->find('set.field');
    event(new $event(new Fieldset));
    $repository->find('set.field');

    SchemaFieldRepository::endRender($render);
})->with([FieldsetSaved::class, FieldsetDeleted::class, FieldsetReset::class]);

/**
 * The allowed content tags after the provider adds its own to the given list.
 *
 * @param  array<array-key, mixed>|string|null  $configured  What the host lists.
 * @return array<array-key, mixed> The list the provider leaves in the configuration.
 */
function allowedContentTagsAfterBoot(array|string|null $configured): array
{
    config()->set('statamic.antlers.allowedContentTags', $configured);

    $provider = new ServiceProvider(app());
    new ReflectionMethod($provider, 'allowContentTags')->invoke($provider);

    return Arr::wrap(config('statamic.antlers.allowedContentTags'));
}

it('adds its tags after the ones the host lists, as a plain list', function (): void {
    $tags = allowedContentTagsAfterBoot(['named' => 'collection']);

    expect($tags)->toBeList()
        ->and(\array_slice($tags, 0, 1))->toBe(['collection'])
        ->and($tags)->toContain('schema_country', 'schema_country:*', 'get_schema_slot:*');
});

it('keeps the default tags and adds its own when the host lists none', function (?string $configured): void {
    $tags = allowedContentTagsAfterBoot($configured);

    expect($tags[0])->toBe('@default')
        ->and($tags)->toContain('schema_thing_refs');
})->with([
    'unset' => [null],
    'one tag as a string' => ['@default'],
]);

it('does not mistake a listed value that merely equals a tag for the tag', function (): void {
    // `true` equals every non-empty string under a loose comparison
    expect(allowedContentTagsAfterBoot([true]))->toContain('schema_country');
});

it('does not list a tag twice when the host already lists it', function (): void {
    $tags = allowedContentTagsAfterBoot(['schema_country']);

    expect(array_keys($tags, 'schema_country', true))->toHaveCount(1);
});

it('runs each of its content tags when Antlers parses stored content as untrusted', function (string $template): void {
    allowedContentTagsAfterBoot(['@default']);

    // An unlisted tag renders as an empty string; a listed one with nothing to resolve renders `[]`
    expect(trim((string) Antlers::parse($template, [], false)))->toBe('[]');
})->with([
    'schema_subject_matter_keywords' => ['{{ schema_subject_matter_keywords mode="direct" current_field="about" direct_scope="subject_matter" }}'],
]);

it('shares one merger registry across the application', function (): void {
    expect(app(IdentifierMergerRegistry::class))->toBe(app(IdentifierMergerRegistry::class));
});
