<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SchemaPropertyReplicatorSets;

/**
 * Memoization tests for SchemaPropertyReplicatorSets::setsForSingleType.
 */
it('returns the same memoized array instance for repeated builds of the same type', function (): void {
    $service = new SchemaPropertyReplicatorSets;
    $method = new ReflectionMethod(
        SchemaPropertyReplicatorSets::class,
        'setsForSingleType'
    );

    // Repeated builds for the same type name reuse one memoized array instance.
    $first = $method->invoke($service, 'Number');
    $second = $method->invoke($service, 'Number');

    expect($first)->toBeArray();
    expect($first)->toHaveKey('number');
    expect($first === $second)->toBeTrue();
});
