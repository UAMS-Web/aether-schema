<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

covers(SchemaTemplateEmitContext::class, SchemaTemplateInstanceWatermarkBag::class);

it('writes back to the arrays the graph build passed in', function (): void {
    $entryIds = ['a'];
    $nodeIds = [];
    $materialized = [];
    $bag = new SchemaTemplateInstanceWatermarkBag;

    $context = new SchemaTemplateEmitContext($entryIds, $nodeIds, $materialized, ['slot'], null, $bag);
    $context->emittedEntryIds[] = 'b';
    $context->emittedNodeIds['#one'] = true;
    $context->materializedFullNodeAtIds['#two'] = true;

    expect($entryIds)->toBe(['a', 'b'])
        ->and($nodeIds)->toBe(['#one' => true])
        ->and($materialized)->toBe(['#two' => true])
        ->and($context->graphEntryIds)->toBe(['slot'])
        ->and($context->contextEntity)->toBeNull()
        ->and($context->templateInstanceWatermarkBag)->toBe($bag);
});

it('starts a watermark bag with nothing issued', function (): void {
    $bag = new SchemaTemplateInstanceWatermarkBag;

    expect($bag->lastIssuedByKey)->toBe([])
        ->and($bag->issuedByRowIdentity)->toBe([]);
});
