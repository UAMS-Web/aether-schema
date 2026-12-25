<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\LabeledValue;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use UAMSWeb\Aether\Schema\Tags\SchemaMedicalCodes;

covers(SchemaMedicalCodes::class);

/**
 * Unit tests for the `schema_medical_codes` Antlers tag.
 *
 * The rows reach the tag from the clinical schema templates; that path is covered end
 * to end in SchemaJsonLdClinicalMedicalCodeTest.
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaMedicalCodesTest.php
 */
function renderMedicalCodes(mixed $codes): string
{
    return trim((string) Antlers::parse('{{ schema_medical_codes :codes="codes" }}', ['codes' => $codes], true));
}

/**
 * @return mixed the decoded JSON
 */
function decodeMedicalCodes(mixed $codes): mixed
{
    return json_decode(renderMedicalCodes($codes), true, 512, JSON_THROW_ON_ERROR);
}

it('exposes schema_medical_codes as the tag handle', function (): void {
    expect(SchemaMedicalCodes::handle())->toBe('schema_medical_codes');
});

it('emits one MedicalCode per row with every value from the row', function (): void {
    expect(decodeMedicalCodes([
        [
            'codingsystem' => 'ICD-10-CM-code',
            'codevalue' => 'E11',
            'name' => 'Type 2 diabetes mellitus',
            'url' => 'https://icd10cmtool.cdc.gov/?fy=FY2026&query=E11',
        ],
        [
            'codingsystem' => 'MeSH-descriptor-ID',
            'codevalue' => 'D003924',
            'name' => 'Diabetes Mellitus, Type 2',
            'url' => 'https://meshb.nlm.nih.gov/record/ui?ui=D003924',
        ],
    ]))->toBe([
        [
            '@type' => 'MedicalCode',
            'codingSystem' => 'ICD-10-CM',
            'codeValue' => 'E11',
            'name' => 'Type 2 diabetes mellitus',
            'url' => 'https://icd10cmtool.cdc.gov/?fy=FY2026&query=E11',
        ],
        [
            '@type' => 'MedicalCode',
            'codingSystem' => 'MeSH',
            'codeValue' => 'D003924',
            'name' => 'Diabetes Mellitus, Type 2',
            'url' => 'https://meshb.nlm.nih.gov/record/ui?ui=D003924',
        ],
    ]);
});

it('names the coding system for each stored option key', function (string $key, string $name): void {
    expect(decodeMedicalCodes([['codingsystem' => $key, 'codevalue' => 'X1']]))
        ->toBe([['@type' => 'MedicalCode', 'codingSystem' => $name, 'codeValue' => 'X1']]);
})->with([
    ['DiseasesDB', 'DiseasesDB'],
    ['ICD-10-CM-code', 'ICD-10-CM'],
    ['ICD-10-PCS-code', 'ICD-10-PCS'],
    ['ICD-11-code', 'ICD-11'],
    ['ICHI-procedure-code', 'ICHI'],
    ['ICPC-2-ID', 'ICPC-2'],
    ['ICPC-3-ID', 'ICPC-3'],
    ['MeSH-descriptor-ID', 'MeSH'],
    ['SNOMED-CT-ID', 'SNOMED-CT'],
    ['RxNorm-ID', 'RxNorm'],
]);

it('emits a coding system outside the option list as stored', function (): void {
    expect(decodeMedicalCodes([['codingsystem' => 'Local catalog', 'codevalue' => 'LC-7']]))
        ->toBe([['@type' => 'MedicalCode', 'codingSystem' => 'Local catalog', 'codeValue' => 'LC-7']]);
});

it('leaves an empty value out of its MedicalCode', function (mixed $empty): void {
    expect(decodeMedicalCodes([
        ['codingsystem' => 'ICD-11-code', 'codevalue' => '5A11', 'name' => $empty, 'url' => $empty],
        ['codingsystem' => $empty, 'codevalue' => $empty, 'name' => 'Hypertension', 'url' => 'https://example.org/htn'],
    ]))->toBe([
        ['@type' => 'MedicalCode', 'codingSystem' => 'ICD-11', 'codeValue' => '5A11'],
        ['@type' => 'MedicalCode', 'name' => 'Hypertension', 'url' => 'https://example.org/htn'],
    ]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace' => ['   '],
    'markup only' => ['<b></b>'],
]);

it('strips markup and surrounding whitespace from a value', function (): void {
    expect(decodeMedicalCodes([['codevalue' => '  E11 ', 'name' => '<em>Type 2</em> diabetes</script>']]))
        ->toBe([['@type' => 'MedicalCode', 'codeValue' => 'E11', 'name' => 'Type 2 diabetes']]);
});

it('skips a row with no value and a row switched off', function (): void {
    expect(decodeMedicalCodes([
        ['codingsystem' => null, 'codevalue' => '', 'name' => ' ', 'url' => null],
        ['enabled' => false, 'codingsystem' => 'RxNorm-ID', 'codevalue' => '860975'],
        ['enabled' => true, 'codingsystem' => 'SNOMED-CT-ID', 'codevalue' => '44054006'],
    ]))->toBe([
        ['@type' => 'MedicalCode', 'codingSystem' => 'SNOMED-CT', 'codeValue' => '44054006'],
    ]);
});

it('outputs nothing when there are no rows to emit', function (mixed $codes): void {
    expect(renderMedicalCodes($codes))->toBe('');
})->with([
    'no rows' => [[]],
    'null' => [null],
    'a string' => ['E11'],
    'only empty rows' => [[['codevalue' => ''], ['name' => null]]],
    'a row that is not a set' => [['E11']],
]);

it('reads augmented rows: a Value over Values sets with a LabeledValue coding system', function (): void {
    $set = new Values([
        'codingsystem' => new LabeledValue('ICPC-3-ID', 'ICPC 3 ID'),
        'codevalue' => new Value('KF', 'codevalue'),
        'name' => 'Hypertension',
        'url' => new Value('', 'url'),
    ]);

    expect(decodeMedicalCodes(new Value([$set], 'schema_code')))
        ->toBe([['@type' => 'MedicalCode', 'codingSystem' => 'ICPC-3', 'codeValue' => 'KF', 'name' => 'Hypertension']]);
});

/**
 * Run the tag directly with the given `codes` and return its raw output.
 */
function medicalCodesDirect(mixed $codes): string
{
    $tag = app(SchemaMedicalCodes::class);
    $tag->setContext([]);
    $tag->setParameters(['codes' => $codes]);

    return $tag->index();
}

it('writes slashes and non-ASCII text unescaped and substitutes invalid UTF-8', function (): void {
    $raw = medicalCodesDirect([
        ['codevalue' => 'E11', 'name' => "Língua \xB1 x", 'url' => 'https://example.org/a/b'],
    ]);

    expect($raw)->toContain('"url":"https://example.org/a/b"')
        ->and($raw)->toContain('Língua')
        ->and($raw)->toContain("\xEF\xBF\xBD");
});

it('unwraps a Value over the rows and over a field when called directly', function (): void {
    // The tag's parameters unwrap one Value level, so the tag itself meets the second
    $raw = medicalCodesDirect(new Value(new Value([
        ['codevalue' => new Value('E11')],
    ])));

    expect(json_decode($raw, true))->toBe([['@type' => 'MedicalCode', 'codeValue' => 'E11']]);
});

it('omits a field whose value is not a scalar and keeps a number as text', function (): void {
    $raw = medicalCodesDirect([
        ['codevalue' => 12345, 'name' => ['not', 'a', 'scalar']],
    ]);

    expect(json_decode($raw, true))->toBe([['@type' => 'MedicalCode', 'codeValue' => '12345']]);
});
