<?php

declare(strict_types=1);

use UAMSWeb\Aether\Schema\Tags\SchemaLanguages;
use Statamic\Facades\Antlers;
use Statamic\Fields\LabeledValue;
use Statamic\Fields\Value;
use Statamic\Tags\Parameters;


/**
 * Unit tests for the `schema_languages` Antlers tag.
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaLanguagesTest.php
 */
function renderLanguages(mixed $languages): mixed
{
    return json_decode(trim((string) Antlers::parse(
        '{{ schema_languages :languages="languages" }}',
        ['languages' => $languages],
        true
    )), true);
}

it('exposes schema_languages as the tag handle', function (): void {
    expect(SchemaLanguages::handle())->toBe('schema_languages');
});

it('maps the augmented multi-select shape to Language nodes', function (): void {
    $languages = [
        ['key' => 'es', 'value' => 'es', 'label' => 'Spanish, Castilian'],
        ['key' => 'vi', 'value' => 'vi', 'label' => 'Vietnamese'],
    ];

    expect(renderLanguages($languages))->toBe([
        [
            '@type' => 'https://schema.org/Language',
            'name' => 'Spanish, Castilian',
            'alternateName' => 'es',
        ],
        [
            '@type' => 'https://schema.org/Language',
            'name' => 'Vietnamese',
            'alternateName' => 'vi',
        ],
    ]);
});

it('maps a LabeledValue to a Language node', function (): void {
    expect(renderLanguages([new LabeledValue('fr', 'French')]))->toBe([
        [
            '@type' => 'https://schema.org/Language',
            'name' => 'French',
            'alternateName' => 'fr',
        ],
    ]);
});

it('emits a code-only Language node for a plain code string', function (): void {
    expect(renderLanguages(['en']))->toBe([
        [
            '@type' => 'https://schema.org/Language',
            'alternateName' => 'en',
        ],
    ]);
});

it('omits the name when the label equals the code', function (): void {
    $languages = [['key' => 'en', 'value' => 'en', 'label' => 'en']];

    expect(renderLanguages($languages))->toBe([
        [
            '@type' => 'https://schema.org/Language',
            'alternateName' => 'en',
        ],
    ]);
});

it('de-duplicates repeated language codes', function (): void {
    $languages = [
        ['key' => 'es', 'value' => 'es', 'label' => 'Spanish, Castilian'],
        ['key' => 'es', 'value' => 'es', 'label' => 'Spanish, Castilian'],
    ];

    expect(renderLanguages($languages))->toHaveCount(1);
});

it('emits nothing for an empty list', function (): void {
    expect(trim((string) Antlers::parse(
        '{{ schema_languages :languages="languages" }}',
        ['languages' => []],
        true
    )))->toBe('');
});

it('emits nothing for a non-array value', function (): void {
    expect(trim((string) Antlers::parse(
        '{{ schema_languages :languages="languages" }}',
        ['languages' => 'es'],
        true
    )))->toBe('');
});

/**
 * The tag's raw output for params built without Parameters::make().
 *
 * make(), the route setParameters() takes, already unwraps a top-level Value, so the
 * tag's own unwrap of `languages` is reached only by params built directly.
 *
 * @param  array<string, mixed>  $parameters
 */
function languagesFromParams(array $parameters): string
{
    $tag = new SchemaLanguages;
    $tag->setContext([]);
    $tag->params = new Parameters($parameters);

    return $tag->index();
}

/**
 * One Language node per code, with a name where one is given, as the tag emits them.
 *
 * @param  array<string, string|null>  $codes  Code => name (null for a code-only node)
 * @return list<array<string, string>>
 */
function languageNodes(array $codes): array
{
    $nodes = [];

    foreach ($codes as $code => $name) {
        $nodes[] = $name === null
            ? ['@type' => 'https://schema.org/Language', 'alternateName' => (string) $code]
            : ['@type' => 'https://schema.org/Language', 'name' => $name, 'alternateName' => (string) $code];
    }

    return $nodes;
}

it('unwraps a languages list passed inside a Value', function (): void {
    expect(languagesFromParams(['languages' => new Value(['en'])]))
        ->toBe('[{"@type":"https://schema.org/Language","alternateName":"en"}]');
});

it('reads Value-wrapped elements in a list', function (): void {
    expect(renderLanguages([new Value('fr'), new Value(['value' => 'es', 'label' => 'Spanish'])]))
        ->toBe(languageNodes(['fr' => null, 'es' => 'Spanish']));
});

it('keeps reading after an element that yields no code', function (): void {
    expect(renderLanguages([5, null, true, '   ', 'en']))->toBe(languageNodes(['en' => null]));
});

it('emits nothing when every element is skipped', function (): void {
    expect(languagesFromParams(['languages' => [5, null, '   ', ['label' => 'No code']]]))->toBe('');
});

it('keeps reading after a duplicate code', function (): void {
    expect(renderLanguages(['es', 'es', 'vi']))->toBe(languageNodes(['es' => null, 'vi' => null]));
});

it('de-duplicates by exact code, so codes that only compare equal loosely both stay', function (): void {
    expect(languagesFromParams(['languages' => ['1', '01']]))
        ->toBe('[{"@type":"https://schema.org/Language","alternateName":"1"},{"@type":"https://schema.org/Language","alternateName":"01"}]');
});

it('trims a plain code string', function (): void {
    expect(renderLanguages(['  en  ']))->toBe(languageNodes(['en' => null]));
});

it('trims the code and label of a LabeledValue', function (): void {
    expect(renderLanguages([new LabeledValue('  fr  ', '  French  ')]))->toBe(languageNodes(['fr' => 'French']));
});

it('reads a LabeledValue whose label is missing, blank or not text as code-only', function (mixed $label): void {
    expect(renderLanguages([new LabeledValue('fr', $label)]))->toBe(languageNodes(['fr' => null]));
})->with([
    'null' => [null],
    'blank' => ['   '],
    'integer' => [5],
]);

it('skips a LabeledValue whose code is blank or not text', function (mixed $code): void {
    expect(renderLanguages([new LabeledValue($code, 'French'), 'en']))->toBe(languageNodes(['en' => null]));
})->with([
    'blank' => ['   '],
    'integer' => [5],
]);

it('trims the code and label of an augmented row', function (): void {
    expect(renderLanguages([['value' => '  es  ', 'label' => '  Spanish  ']]))->toBe(languageNodes(['es' => 'Spanish']));
});

it('reads the code from value before key, and from key when value is absent', function (): void {
    expect(renderLanguages([
        ['key' => 'xx', 'value' => 'es', 'label' => 'Spanish'],
        ['key' => 'vi', 'label' => 'Vietnamese'],
    ]))->toBe(languageNodes(['es' => 'Spanish', 'vi' => 'Vietnamese']));
});

it('reads a row whose label is blank or not text as code-only', function (mixed $label): void {
    expect(renderLanguages([['value' => 'es', 'label' => $label]]))->toBe(languageNodes(['es' => null]));
})->with([
    'blank' => ['   '],
    'integer' => [5],
]);

it('skips a row whose code is blank or not text', function (mixed $code): void {
    expect(renderLanguages([['value' => $code, 'label' => 'Spanish'], 'en']))->toBe(languageNodes(['en' => null]));
})->with([
    'blank' => ['   '],
    'integer' => [5],
]);

it('keeps non-ASCII characters and slashes unescaped', function (): void {
    expect(languagesFromParams(['languages' => [['value' => 'x/y', 'label' => 'Café/Língua']]]))
        ->toBe('[{"@type":"https://schema.org/Language","name":"Café/Língua","alternateName":"x/y"}]');
});

it('emits nothing when the nodes cannot be encoded as JSON', function (): void {
    expect(languagesFromParams(['languages' => ["bad\xB1code"]]))->toBe('');
});

it('emits the schema.org Language URI as the @type', function (): void {
    // LANGUAGE_TYPE is a plain constant; this pins its value.
    expect(new ReflectionClassConstant(SchemaLanguages::class, 'LANGUAGE_TYPE')->getValue())
        ->toBe('https://schema.org/Language');
});
