<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

/**
 * @covers \UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService::getMultisiteSchemaOverrides
 *
 * @command  vendor/bin/pest tests/Integration/Templates/SchemaTemplatesCascadeServiceRequestMemoTest.php
 */
it('returns the same memoized array instance for repeated reads of the same site', function (): void {
    $service = app(SchemaTemplatesCascadeService::class);
    $method = new ReflectionMethod(
        SchemaTemplatesCascadeService::class,
        'getMultisiteSchemaOverrides'
    );

    $first = $method->invoke($service, 'default');
    $second = $method->invoke($service, 'default');

    expect($first)->toBeArray();
    expect($first)->toHaveKey('schema_subject');
    expect($first)->toHaveKey('schema_website');

    // Repeated reads for the same site handle reuse one memoized array instance.
    expect($first === $second)->toBeTrue();
});
