<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Statamic\Facades\GlobalSet;
use Statamic\Fields\FieldRepository;
use UAMSWeb\Aether\Schema\ServiceProvider;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

covers(ServiceProvider::class);

/**
 * The `schema_templates` configuration after the add-on registers over a host's.
 *
 * @param  array<string, mixed>  $host
 */
function schemaTemplatesConfigOver(array $host): mixed
{
    $application = new Application;
    $application->instance('config', $config = new Repository(['schema_templates' => $host]));

    new ServiceProvider($application)->register();

    return $config->get('schema_templates');
}

it('supplies the engine defaults and none of the host handles', function (): void {
    expect(config('schema_templates.json_ld_cache.bust_cache_key'))->toBe('schema_templates:json_ld:bust')
        ->and(config('schema_templates.json_ld_cache.invalidate_entry_collections'))->toBe([])
        ->and(config('schema_templates.json_ld_cache.invalidate_global_set_handles'))->toBe([])
        ->and(config('schema_templates.json_ld_cache.warm.global_entry_fields_by_collection'))->toBe([])
        ->and(config('schema_templates.json_ld_cache.warm.global_taxonomy_entry_traversals'))->toBe([])
        ->and(config('schema_templates.training_accreditors'))->toBeNull();
});

it('lets a host value override a default and keeps the rest', function (): void {
    expect(schemaTemplatesConfigOver([
        'training_accreditors' => ['kept' => true],
        'json_ld_cache' => ['ttl_seconds' => 5, 'invalidate_entry_collections' => ['news']],
    ]))
        ->toHaveKey('training_accreditors.kept', true)
        ->toHaveKey('json_ld_cache.ttl_seconds', 5)
        ->toHaveKey('json_ld_cache.invalidate_entry_collections', ['news'])
        ->toHaveKey('json_ld_cache.bust_cache_key', 'schema_templates:json_ld:bust')
        ->toHaveKey('json_ld_compose_profile.top_n', 10);
});

it('reads the global set the host names', function (?string $configured, string $expected): void {
    config()->set('aether-schema.multisite_settings_global_set', $configured);
    GlobalSet::shouldReceive('findByHandle')->once()->with($expected)->andReturnNull();

    $service = app(SchemaTemplatesCascadeService::class);
    $read = new ReflectionMethod($service, 'getMultisiteSchemaOverrides');

    expect($read->invoke($service, 'default'))->toBe(['schema_subject' => null, 'schema_website' => null]);
})->with([
    'a host handle' => ['host_settings', 'host_settings'],
    'no value' => [null, 'uams_multisite_settings'],
    'an empty value' => ['', 'uams_multisite_settings'],
]);

it('wraps the field repository Statamic resolves', function (): void {
    expect(app(FieldRepository::class))->toBeInstanceOf(SchemaFieldRepository::class);
});

it('publishes the schema templates settings', function (): void {
    expect(ServiceProvider::pathsToPublish(ServiceProvider::class, 'aether-schema-templates-config'))
        ->toHaveCount(1)
        ->toContain(config_path('schema_templates.php'));
});

it('leaves a cached configuration as it was', function (): void {
    $application = new class extends Application
    {
        public function configurationIsCached(): bool
        {
            return true;
        }
    };
    $application->instance('config', $config = new Repository(['schema_templates' => ['kept' => true]]));

    new ServiceProvider($application)->register();

    expect($config->get('schema_templates'))->toBe(['kept' => true]);
});
