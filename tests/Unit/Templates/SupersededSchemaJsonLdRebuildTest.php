<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SupersededSchemaJsonLdRebuild;

/**
 * Recognizing the superseded-rebuild signal anywhere in an exception chain.
 *
 * @command  vendor/bin/pest tests/Unit/Templates/SupersededSchemaJsonLdRebuildTest.php
 */
it('recognizes the signal itself', function (): void {
    expect(SupersededSchemaJsonLdRebuild::isCauseOf(new SupersededSchemaJsonLdRebuild))->toBeTrue();
});

it('recognizes the signal under one wrapper or several', function (int $depth): void {
    $exception = new SupersededSchemaJsonLdRebuild;
    for ($level = 0; $level < $depth; $level++) {
        $exception = new RuntimeException('wrapped', 0, $exception);
    }

    expect(SupersededSchemaJsonLdRebuild::isCauseOf($exception))->toBeTrue();
})->with([
    'one wrapper' => [1],
    'three wrappers' => [3],
]);

it('does not recognize an exception chain that never holds the signal', function (): void {
    $chain = new RuntimeException('outer', 0, new LogicException('inner', 0, new InvalidArgumentException('root')));

    expect(SupersededSchemaJsonLdRebuild::isCauseOf($chain))->toBeFalse()
        ->and(SupersededSchemaJsonLdRebuild::isCauseOf(new RuntimeException('alone')))->toBeFalse();
});
