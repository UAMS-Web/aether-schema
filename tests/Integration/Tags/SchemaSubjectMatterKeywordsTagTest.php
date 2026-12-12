<?php

declare(strict_types=1);

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use UAMSWeb\Aether\Schema\Tags\SchemaSubjectMatterKeywords;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;
use UAMSWeb\Aether\Schema\Templates\SchemaThingFromRelationshipResolver;

uses(MockeryPHPUnitIntegration::class);

/**
 * @covers \UAMSWeb\Aether\Schema\Tags\SchemaSubjectMatterKeywords
 */
it('index delegates to resolver with normalized mode', function (): void {
    $expected = '["kw"]';

    /** @var SchemaThingFromRelationshipResolver&MockInterface $resolver */
    $resolver = double(SchemaThingFromRelationshipResolver::class);
    $resolver->shouldReceive('resolveSubjectMatterKeywords')
        ->once()
        ->withArgs(
            fn (array $context, array $params): bool => $params['mode'] === 'direct'
                && ($params['current_field'] ?? null) === 'gallery'
        )
        ->andReturn($expected);

    app()->instance(SchemaThingFromRelationshipResolver::class, $resolver);

    $tag = new SchemaSubjectMatterKeywords;
    $tag->setContext([
        'gallery' => [],
    ]);
    $tag->setParameters([
        'mode' => ' DIRECT ',
        'current_field' => 'gallery',
    ]);

    expect($tag->index())->toBe($expected);
});

/**
 * Every resolver parameter the tag forwards besides `mode` and `emit_context`.
 *
 * @return list<string>
 */
function subjectMatterKeywordsForwardedParams(): array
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
function subjectMatterKeywordsResolverParams(array $params, array $context = []): array
{
    /** @var array<string, mixed> $received */
    $received = [];

    /** @var SchemaThingFromRelationshipResolver&MockInterface $resolver */
    $resolver = double(SchemaThingFromRelationshipResolver::class);
    $resolver->shouldReceive('resolveSubjectMatterKeywords')
        ->once()
        ->andReturnUsing(function (array $ctx, array $p) use (&$received): string {
            /** @var array<string, mixed> $p */
            $received = $p;

            return '[]';
        });

    app()->instance(SchemaThingFromRelationshipResolver::class, $resolver);

    $tag = new SchemaSubjectMatterKeywords;
    $tag->setContext($context);
    $tag->setParameters($params);

    expect($tag->index())->toBe('[]');

    return $received;
}

/**
 * A bare emit context, the shape `SchemaOutputService` builds.
 */
function subjectMatterKeywordsEmitContext(): SchemaTemplateEmitContext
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

    foreach (subjectMatterKeywordsForwardedParams() as $key) {
        $params[$key] = 'value-of-'.$key;
    }

    $received = subjectMatterKeywordsResolverParams($params);

    expect(array_keys($received))->toBe(['mode', ...subjectMatterKeywordsForwardedParams(), 'emit_context']);

    foreach (subjectMatterKeywordsForwardedParams() as $key) {
        expect($received[$key])->toBe('value-of-'.$key);
    }
});

it('lowercases and trims a string mode, and defaults any other to direct', function (mixed $mode, string $expected): void {
    expect(subjectMatterKeywordsResolverParams(['mode' => $mode])['mode'])->toBe($expected);
})->with([
    'a padded uppercase string' => [' Secondary ', 'secondary'],
    'a non-string' => [['secondary'], 'direct'],
]);

it('passes the emit context on top of the runtime stack', function (): void {
    $fromStack = subjectMatterKeywordsEmitContext();
    $fromScope = subjectMatterKeywordsEmitContext();

    SchemaTemplateEmitContextRuntimeStack::push($fromStack);

    try {
        $received = subjectMatterKeywordsResolverParams([], [
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => $fromScope,
        ]);
    } finally {
        SchemaTemplateEmitContextRuntimeStack::pop();
    }

    expect($received['emit_context'])->toBe($fromStack);
});

it('reads the emit context from the Antlers scope when the stack is empty', function (): void {
    $fromScope = subjectMatterKeywordsEmitContext();

    $received = subjectMatterKeywordsResolverParams([], [
        SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => $fromScope,
    ]);

    expect($received['emit_context'])->toBe($fromScope);
});

it('passes no emit context when neither the stack nor the scope holds one', function (): void {
    $received = subjectMatterKeywordsResolverParams([], [
        SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => 'not a context',
    ]);

    expect($received)->toHaveKey('emit_context')
        ->and($received['emit_context'])->toBeNull();
});
