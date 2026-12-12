<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Templates\SchemaPropertyValidator;

/**
 * Behavior of SchemaPropertyValidator (src/Templates/SchemaPropertyValidator.php):
 * resolve the valid Schema.org properties for a type (from the SchemaType enum
 * vocabulary, falling back to reflecting the Spatie schema-org class when the enum has
 * none; empty for unknown types), drop superseded properties, and report a node's
 * invalid property keys.
 *
 * @command  vendor/bin/pest tests/Unit/Templates/SchemaPropertyValidatorTest.php
 */
beforeEach(function (): void {
    // The per-type cache is static; clear it so each case computes from scratch.
    new ReflectionProperty(SchemaPropertyValidator::class, 'cache')->setValue(null, []);
});

afterEach(function (): void {
    // And clear it after, so a seeded entry cannot reach a later file in the process.
    new ReflectionProperty(SchemaPropertyValidator::class, 'cache')->setValue(null, []);
});

it('returns the valid Schema.org properties for a type', function (string $type, array $expected): void {
    $valid = SchemaPropertyValidator::validPropertiesForType($type);

    expect($valid)->not->toBeEmpty();
    expect($valid)->toContain(...$expected);
})->with([
    'WebPage' => ['WebPage', ['url', 'name', 'description', 'about', 'isPartOf']],
    '3DModel, from the enum' => ['3DModel', ['name', 'encoding', 'encodingFormat']],
    'Credential, from the enum' => ['Credential', ['name', 'credentialCategory', 'recognizedBy']],
]);

it('returns an empty list for an unknown type', function (): void {
    expect(SchemaPropertyValidator::validPropertiesForType('UnknownTypeThatDoesNotExist'))->toBe([]);
});

it('reports no invalid properties when a node only has valid ones', function (): void {
    $node = [
        '@type' => 'WebPage',
        'url' => 'https://example.test/',
        'name' => 'Example',
        'description' => 'A page',
        'isPartOf' => ['@id' => 'https://example.test/#website'],
        'about' => ['@id' => 'https://example.test/#organization'],
    ];

    expect(SchemaPropertyValidator::invalidProperties('WebPage', $node))->toBe([]);
});

it('returns the invalid property keys in node order', function (): void {
    $node = [
        '@type' => 'WebPage',
        'url' => 'https://example.test/',
        'notARealProperty' => 'value',
        'alsoInvalid' => 1,
    ];

    expect(SchemaPropertyValidator::invalidProperties('WebPage', $node))->toBe(['notARealProperty', 'alsoInvalid']);
});

it('falls back to the Spatie class when the enum has no properties for the type', function (): void {
    // ProductReturnPolicy is a Spatie class the enum vocabulary does not cover. Its
    // setters become the properties, including two the SchemaProperty enum lacks,
    // and none of BaseType's own public methods are among them.
    expect(SchemaPropertyValidator::validPropertiesForType('ProductReturnPolicy'))->toBe([
        'additionalType',
        'alternateName',
        'description',
        'disambiguatingDescription',
        'identifier',
        'image',
        'mainEntityOfPage',
        'name',
        'owner',
        'potentialAction',
        'productReturnDays',
        'productReturnLink',
        'sameAs',
        'subjectOf',
        'url',
    ]);
});

it('strips a leading backslash before looking the Spatie class up', function (): void {
    // DeliveryTimeSettings is a Spatie class the enum lacks and no other test loads.
    // Without the strip, the lookup name carries a doubled separator, which Composer
    // resolves to the same file: that include declares the real class, and the
    // misspelled name still does not exist, so the result is empty. Were the class
    // already loaded, the second include would instead be a fatal redeclare, which
    // the mutation plugin cannot score.
    expect(SchemaPropertyValidator::validPropertiesForType('\\DeliveryTimeSettings'))->toContain('deliveryTime');
});

it('returns an empty list for a Spatie class that has no setters of its own', function (): void {
    expect(SchemaPropertyValidator::validPropertiesForType('CssSelectorType'))->toBe([]);
});

it('drops superseded properties and keeps their replacements', function (): void {
    $valid = SchemaPropertyValidator::validPropertiesForType('Movie');

    expect($valid)->not->toContain('actors')
        ->and($valid)->toContain('actor');
});

it('returns the properties sorted', function (): void {
    $valid = SchemaPropertyValidator::validPropertiesForType('WebPage');
    $sorted = $valid;
    sort($sorted);

    expect($valid)->toBe($sorted);
});

it('returns the same list from its cache on a second call', function (): void {
    $first = SchemaPropertyValidator::validPropertiesForType('ProductReturnPolicy');

    expect(SchemaPropertyValidator::validPropertiesForType('ProductReturnPolicy'))->toBe($first)
        ->and(new ReflectionProperty(SchemaPropertyValidator::class, 'cache')->getValue())->toHaveKey('ProductReturnPolicy');
});

it('serves a cached list without recomputing it', function (): void {
    new ReflectionProperty(SchemaPropertyValidator::class, 'cache')->setValue(null, ['WebPage' => ['onlyThis']]);

    expect(SchemaPropertyValidator::validPropertiesForType('WebPage'))->toBe(['onlyThis']);
});

it('always allows the reserved JSON-LD keys', function (): void {
    $node = ['@context' => 'https://schema.org', '@type' => 'Thing', '@id' => '#x', 'name' => 'X'];

    expect(SchemaPropertyValidator::invalidProperties('UnknownTypeThatDoesNotExist', $node))->toBe(['name']);
});

it('skips Spatie methods that do not take exactly one argument', function (): void {
    // MultiTypedEntity's getNodes() takes none, and Graph's add(), get() and has() take
    // two, so none of them read as a property. What does survive is pinned as-is:
    // these are helper classes rather than Schema.org types.
    $multiTyped = SchemaPropertyValidator::validPropertiesForType('MultiTypedEntity');
    $graph = SchemaPropertyValidator::validPropertiesForType('Graph');

    // MultiTypedEntity declares __call first and lists its setters out of order, so
    // this exact list also pins that an inherited method is skipped rather than ending
    // the scan, and that the result is sorted.
    expect($multiTyped)->toBe(['add', 'get', 'getOrCreate', 'has', 'set'])
        ->and($graph)->not->toContain('add', 'get', 'has', 'getNodes')
        ->and($graph)->toBe(['__construct']);
});

it('keeps scanning past an inherited method declared first', function (): void {
    // ThreeDimensionalModel declares getType(), a BaseType name, before its setters.
    expect(SchemaPropertyValidator::validPropertiesForType('ThreeDimensionalModel'))->toHaveCount(143);
});
