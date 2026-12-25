<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Tags\SchemaLocationIdentifiers;
use Statamic\Facades\Antlers;
use Statamic\Fields\LabeledValue;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use Statamic\Tags\Parameters;


/**
 * Unit tests for the `schema_location_identifiers` Antlers tag.
 *
 * Engine-path augmented shapes (replicator `Values` rows, `LabeledValue` gate,
 * single-element flattening) are covered end-to-end in SchemaJsonLdLocationTest.
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaLocationIdentifiersTest.php
 */
const ID_TAG = '{{ schema_location_identifiers :npi="npi" :npi_enabled="npi_enabled" '
    .':va_substation_id="va_substation_id" :ahaid="ahaid" :hospital_ccn_id="hospital_ccn_id" }}';

/**
 * @param  array<string, mixed>  $vars
 */
function renderLocationIdentifiers(array $vars): mixed
{
    $context = array_merge([
        'npi' => null,
        'npi_enabled' => null,
        'va_substation_id' => null,
        'ahaid' => null,
        'hospital_ccn_id' => null,
    ], $vars);

    return json_decode(trim((string) Antlers::parse(ID_TAG, $context, true)), true);
}

it('exposes schema_location_identifiers as the tag handle', function (): void {
    expect(SchemaLocationIdentifiers::handle())->toBe('schema_location_identifiers');
});

it('emits a National Provider Identifier PropertyValue with its propertyID', function (): void {
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => true,
        'npi' => [['item' => '1234567890']],
    ]);

    expect($identifiers)->toBe([
        [
            '@type' => 'PropertyValue',
            'name' => 'National Provider Identifier',
            'alternateName' => [
                'NPI number',
                'NPI',
                'National Provider ID number',
                'National Provider ID',
                'National Provider Identifier number',
            ],
            'propertyID' => 'https://www.wikidata.org/wiki/Property:P9450',
            'value' => '1234567890',
        ],
    ]);
});

it('emits one PropertyValue per NPI replicator row', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => true,
        'npi' => [['item' => '1234567890'], ['item' => '9876543210']],
    ]);

    expect($identifiers)->toHaveCount(2);
    expect(array_column($identifiers, 'value'))->toBe(['1234567890', '9876543210']);
});

it('suppresses NPI when the npi gate is explicitly false', function (): void {
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => false,
        'npi' => [['item' => '1234567890']],
    ]);

    expect($identifiers)->toBeNull();
});

it('treats an absent gate as open so NPI emits on presence alone', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'npi' => [['item' => '1234567890']],
    ]);

    expect($identifiers)->toHaveCount(1);
    expect($identifiers[0]['value'])->toBe('1234567890');
});

it('reads a LabeledValue gate', function (): void {
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => new LabeledValue(true, 'Yes'),
        'npi' => [['item' => '1234567890']],
    ]);

    expect($identifiers)->toHaveCount(1);
});

it('emits the STA6A, AHAID and CCN PropertyValues in source order', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'va_substation_id' => '123ABC',
        'ahaid' => '1234567',
        'hospital_ccn_id' => '044001',
    ]);

    expect(array_column($identifiers, 'name'))->toBe([
        'STA6A',
        'American Hospital Association Hospital Identifier',
        'CMS Certification Number',
    ]);
    expect(array_column($identifiers, 'value'))->toBe(['123ABC', '1234567', '044001']);

    // STA6A and CCN assert no propertyID (no authoritative registry URI).
    expect($identifiers[0])->not->toHaveKey('propertyID');
    expect($identifiers[2])->not->toHaveKey('propertyID');
});

it('emits identifiers in the npi → va → ahaid → ccn order', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => true,
        'npi' => [['item' => '1234567890']],
        'va_substation_id' => '123ABC',
        'ahaid' => '1234567',
        'hospital_ccn_id' => '044001',
    ]);

    expect(array_column($identifiers, 'value'))
        ->toBe(['1234567890', '123ABC', '1234567', '044001']);
});

it('strips tags from an identifier value for defense in depth', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'ahaid' => '12<script>alert(1)</script>34567',
    ]);

    expect($identifiers[0]['value'])->toBe('12alert(1)34567');
});

it('skips blank and whitespace-only identifier values', function (): void {
    /** @var array<int, array<string, mixed>> $identifiers */
    $identifiers = renderLocationIdentifiers([
        'npi_enabled' => true,
        'npi' => [['item' => '   '], ['item' => '1234567890']],
        'va_substation_id' => '',
        'ahaid' => '   ',
    ]);

    expect($identifiers)->toHaveCount(1);
    expect($identifiers[0]['value'])->toBe('1234567890');
});

it('emits nothing when no identifier is present', function (): void {
    expect(trim((string) Antlers::parse(ID_TAG, [
        'npi' => null,
        'npi_enabled' => null,
        'va_substation_id' => null,
        'ahaid' => null,
        'hospital_ccn_id' => null,
    ], true)))->toBe('');
});

/**
 * The tag's raw output for params built without Parameters::make().
 *
 * make(), the route setParameters() takes, already unwraps a top-level Value, so the
 * tag's own unwrap of `npi` and `npi_enabled` is reached only by params built directly.
 *
 * @param  array<string, mixed>  $parameters
 */
function identifiersFromParams(array $parameters): string
{
    $tag = new SchemaLocationIdentifiers;
    $tag->setContext([]);
    $tag->params = new Parameters($parameters);

    return $tag->index();
}

/**
 * The `value` of each PropertyValue the tag emits for these params.
 *
 * @param  array<string, mixed>  $parameters
 * @return list<string>
 */
function identifierValuesFromParams(array $parameters): array
{
    $json = identifiersFromParams($parameters);

    if ($json === '') {
        return [];
    }

    /** @var list<array{value: string}> $nodes */
    $nodes = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    return array_column($nodes, 'value');
}

it('opens the npi gate for each truthy form, and only those', function (mixed $gate, array $expected): void {
    expect(identifierValuesFromParams(['npi_enabled' => $gate, 'npi' => [['item' => '1234567890']]]))->toBe($expected);
})->with([
    'true' => [true, ['1234567890']],
    'integer 1' => [1, ['1234567890']],
    'string 1' => ['1', ['1234567890']],
    'string true' => ['true', ['1234567890']],
    'integer 0' => [0, []],
    'integer 2' => [2, []],
    'string false' => ['false', []],
    'string yes' => ['yes', []],
]);

it('unwraps an npi gate passed inside a Value', function (mixed $gate, array $expected): void {
    expect(identifierValuesFromParams(['npi_enabled' => new Value($gate), 'npi' => [['item' => '1234567890']]]))->toBe($expected);
})->with([
    'open' => [true, ['1234567890']],
    'closed' => [false, []],
]);

it('unwraps an npi list passed inside a Value', function (): void {
    expect(identifierValuesFromParams(['npi' => new Value([['item' => '1234567890']])]))->toBe(['1234567890']);
});

it('emits nothing for an npi value that is not a list', function (): void {
    expect(identifiersFromParams(['npi' => '1234567890']))->toBe('');
});

it('reads the item of a replicator Values row, and skips one without an item', function (): void {
    expect(identifierValuesFromParams(['npi' => [
        new Values(['item' => '1234567890']),
        new Values(['other' => '5555555555']),
        new Values(['item' => '9876543210']),
    ]]))->toBe(['1234567890', '9876543210']);
});

it('reads a bare string row as the identifier itself', function (): void {
    expect(identifierValuesFromParams(['npi' => ['1234567890', ['item' => '9876543210']]]))->toBe(['1234567890', '9876543210']);
});

it('skips a row that is neither a set, an array nor text', function (): void {
    expect(identifierValuesFromParams(['npi' => [null, new stdClass, '1234567890']]))->toBe(['1234567890']);
});

it('unwraps Value and LabeledValue identifier values', function (): void {
    expect(identifierValuesFromParams([
        'npi' => [['item' => new Value('1234567890')], ['item' => new LabeledValue('9876543210', 'Clinic')]],
        'ahaid' => new LabeledValue('1234567', 'AHA'),
    ]))->toBe(['1234567890', '9876543210', '1234567']);
});

it('reads an integer identifier as text', function (): void {
    expect(identifierValuesFromParams(['ahaid' => 1234567]))->toBe(['1234567']);
});

it('emits nothing for an identifier value that is not a scalar', function (): void {
    expect(identifiersFromParams(['ahaid' => ['1234567'], 'hospital_ccn_id' => new stdClass]))->toBe('');
});

it('keeps non-ASCII characters and slashes unescaped', function (): void {
    expect(identifiersFromParams(['hospital_ccn_id' => 'Café/044001']))
        ->toContain('"value":"Café/044001"', '"Medicare/Medicaid provider number"');
});

it('emits nothing when the identifiers cannot be encoded as JSON', function (): void {
    expect(identifiersFromParams(['hospital_ccn_id' => "bad\xB1id"]))->toBe('');
});
