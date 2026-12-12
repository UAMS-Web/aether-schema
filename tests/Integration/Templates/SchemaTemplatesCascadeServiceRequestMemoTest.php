<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

/**
 * @covers \UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService::getMultisiteSchemaOverrides
 *
 * Mutation: not recorded. An earlier figure here (100% on UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService,
 * 5 mutants, --covered-only) named no command or revision and was removed.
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
