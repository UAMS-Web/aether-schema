<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Facades\Antlers;
use UAMSWeb\Aether\Schema\Tags\SchemaThingFromRelationship;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

uses(MockeryPHPUnitIntegration::class);

/**
 * Unit tests for the `schema_thing_from_relationship` Antlers tag.
 */
it('passes context and params to the resolver', function (): void {
    // Define the expected JSON output.
    $expectedJson = '[{"@type":"ImageObject","@id":"https://cdn.example/x.jpg","url":"https://cdn.example/x.jpg"}]';

    // Mock the SchemaThingFromRelationshipResolver and bind it into the container.
    $mock = double(SchemaThingFromRelationshipResolver::class);

    // Expect the resolve method to be called once with the correct arguments.
    $mock->shouldReceive('resolve')
        ->once()
        ->withArgs(fn (array $context, array $params): bool => isset($context['gallery'])
                && $params['current_field'] === 'gallery'
                && ($params['direct_scope'] ?? null) === null
                && ($params['nested_scope'] ?? null) === null
                && $params['current_field_replicator'] === null
                && $params['secondary_field_replicator'] === null
                && $params['current_field_replicator_relationship_field'] === null
                && $params['secondary_field_replicator_relationship_field'] === null
                && $params['global_handle'] === null
                && $params['global_field'] === null
                && $params['schema_object'] === 'template-uuid'
                && $params['mode'] === 'direct')
        ->andReturn($expectedJson);

    app()->instance(SchemaThingFromRelationshipResolver::class, $mock);

    // Parse the Antlers template.
    $output = Antlers::parse(
        '{{ schema_thing_from_relationship current_field="gallery" schema_object="template-uuid" }}',
        [
            'gallery' => [],
        ],
        true
    );

    // Assert that the output is the expected JSON.
    expect(trim((string) $output))->toBe($expectedJson);
});

/**
 * Every resolver parameter the tag forwards besides `mode` and `emit_context`.
 *
 * @return list<string>
 */
function thingFromRelationshipForwardedParams(): array
{
    return [
        'secondary_context', 'global_handle', 'global_field', 'current_field', 'secondary_field',
        'current_field_replicator', 'secondary_field_replicator',
        'current_field_replicator_relationship_field', 'secondary_field_replicator_relationship_field',
        'secondary_scope', 'direct_scope', 'nested_scope', 'intermediate_scope', 'merge_source_context',
        'tertiary_field', 'tertiary_field_replicator', 'tertiary_field_replicator_relationship_field',
        'current_limit', 'secondary_limit', 'schema_object',
        'direct_term_data_equals_field', 'direct_term_data_equals_value',
    ];
}

/**
 * Run the tag against a resolver that records the parameters it receives.
 *
 * @param  array<string, mixed>  $params  Tag parameters
 * @param  array<string, mixed>  $context  Antlers context
 * @return array<string, mixed> The parameters the resolver received
 */
function thingFromRelationshipResolverParams(array $params, array $context = []): array
{
    /** @var array<string, mixed> $received */
    $received = [];

    /** @var SchemaThingFromRelationshipResolver&MockInterface $resolver */
    $resolver = double(SchemaThingFromRelationshipResolver::class);
    $resolver->shouldReceive('resolve')
        ->once()
        ->andReturnUsing(function (array $ctx, array $p) use (&$received): string {
            /** @var array<string, mixed> $p */
            $received = $p;

            return '[]';
        });

    app()->instance(SchemaThingFromRelationshipResolver::class, $resolver);

    $tag = new SchemaThingFromRelationship;
    $tag->setContext($context);
    $tag->setParameters($params);

    expect($tag->index())->toBe('[]');

    return $received;
}

/**
 * A bare emit context, the shape `SchemaOutputService` builds.
 */
function thingFromRelationshipEmitContext(): SchemaTemplateEmitContext
{
    $entryIds = [];
    $nodeIds = [];
    $materialized = [];

    return new SchemaTemplateEmitContext(
        $entryIds,
        $nodeIds,
        $materialized,
        [],
        null,
        new SchemaTemplateInstanceWatermarkBag
    );
}

it('forwards every resolver parameter under its own name', function (): void {
    $params = [];

    foreach (thingFromRelationshipForwardedParams() as $key) {
        $params[$key] = 'value-of-'.$key;
    }

    $received = thingFromRelationshipResolverParams($params);

    expect(array_keys($received))->toBe(['mode', ...thingFromRelationshipForwardedParams(), 'emit_context']);

    foreach (thingFromRelationshipForwardedParams() as $key) {
        expect($received[$key])->toBe('value-of-'.$key);
    }
});

it('lowercases and trims a string mode, and defaults any other to direct', function (mixed $mode, string $expected): void {
    expect(thingFromRelationshipResolverParams(['mode' => $mode])['mode'])->toBe($expected);
})->with([
    'a padded uppercase string' => [' Secondary ', 'secondary'],
    'a non-string' => [['secondary'], 'direct'],
]);

it('passes the emit context on top of the runtime stack', function (): void {
    $fromStack = thingFromRelationshipEmitContext();
    $fromScope = thingFromRelationshipEmitContext();

    SchemaTemplateEmitContextRuntimeStack::push($fromStack);

    try {
        $received = thingFromRelationshipResolverParams([], [
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => $fromScope,
        ]);
    } finally {
        SchemaTemplateEmitContextRuntimeStack::pop();
    }

    expect($received['emit_context'])->toBe($fromStack);
});

it('reads the emit context from the Antlers scope when the stack is empty', function (): void {
    $fromScope = thingFromRelationshipEmitContext();

    $received = thingFromRelationshipResolverParams([], [
        SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => $fromScope,
    ]);

    expect($received['emit_context'])->toBe($fromScope);
});

it('passes no emit context when neither the stack nor the scope holds one', function (): void {
    $received = thingFromRelationshipResolverParams([], [
        SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => 'not a context',
    ]);

    expect($received)->toHaveKey('emit_context')
        ->and($received['emit_context'])->toBeNull();
});
