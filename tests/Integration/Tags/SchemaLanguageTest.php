<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\Value;
use Statamic\Tags\Parameters;
use UAMSWeb\Aether\Schema\Tags\SchemaLanguage;

/**
 * Unit tests for the `schema_language` Antlers tag (`SchemaLanguage`).
 *
 * Asserts JSON-LD-friendly output: `Language` maps for known enum codes, JSON
 * strings for schema.org Text when a code is unknown, single object vs array
 * wrapping, `delimiter` splitting, `:codes` array binding, and
 * `standard="iso639"` vs `bcp47`.
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaLanguageTest.php
 */
it('outputs a language array for bcp47 comma-separated codes', function (): void {
    // Parse the tag with two known BCP 47 codes
    $output = (string) Antlers::parse(
        '{{ schema_language codes="en, es" standard="bcp47" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the payload is a two-element list
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.@type'))->toBe('Language');
    expect(data_get($decoded, '0.alternateName'))->toBe('en');
    expect(data_get($decoded, '1.@type'))->toBe('Language');
    expect(data_get($decoded, '1.alternateName'))->toBe('es');
});

it('outputs a single object for a single bcp47 code', function (): void {
    // Parse the tag with one BCP 47 code
    $output = (string) Antlers::parse(
        '{{ schema_language codes="en" standard="bcp47" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the payload is a single Language object
    expect($decoded)->toBeArray();
    expect(data_get($decoded, '@type'))->toBe('Language');
    expect(data_get($decoded, 'alternateName'))->toBe('en');
});

it('outputs a json string for an unknown bcp47 code', function (): void {
    // Parse the tag with a code that has no enum case
    $output = (string) Antlers::parse(
        '{{ schema_language codes="__no_such_bcp47__" standard="bcp47" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the payload is the plain string code
    expect($decoded)->toBe('__no_such_bcp47__');
});

it('emits language objects and a text string for mixed known and unknown bcp47 codes', function (): void {
    // Parse the tag with one valid and one invalid code
    $output = (string) Antlers::parse(
        '{{ schema_language codes="en,__bad__,es" standard="bcp47" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert three entries with Text fallback in the middle
    expect($decoded)->toHaveCount(3);
    expect(data_get($decoded, '0.@type'))->toBe('Language');
    expect(data_get($decoded, '1'))->toBe('__bad__');
    expect(data_get($decoded, '2.@type'))->toBe('Language');
});

it('splits codes using a custom delimiter', function (): void {
    // Parse the tag with pipe-separated codes
    $output = (string) Antlers::parse(
        '{{ schema_language codes="en|es" delimiter="|" standard="bcp47" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert two Language objects were produced
    expect($decoded)->toHaveCount(2);
});

it('accepts a bound array codes parameter', function (): void {
    // Parse the tag with a bound array of codes
    $output = (string) Antlers::parse(
        '{{ schema_language :codes="langs" standard="bcp47" }}',
        [
            'langs' => ['en', 'es'],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert two Language objects were produced
    expect($decoded)->toHaveCount(2);
});

it('uses the language enum for the iso639 standard', function (): void {
    // Parse the tag with ISO 639-3 style codes
    $output = (string) Antlers::parse(
        '{{ schema_language codes="eng,fra" standard="iso639" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert two Language objects reference stored codes
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.alternateName'))->toBe('eng');
    expect(data_get($decoded, '1.alternateName'))->toBe('fra');
    expect(data_get($decoded, '0.@type'))->toBe('Language');
});

it('matches tag output via the json ld for single language code helper', function (): void {
    // Build Language JSON-LD via the static helper for `en`
    $fromHelper = SchemaLanguage::jsonLdForSingleLanguageCode('en', 'bcp47');

    // Parse the tag with the same code for comparison
    $fromTag = json_decode(
        (string) Antlers::parse(
            '{{ schema_language codes="en" standard="bcp47" }}',
            [],
            true
        ),
        true
    );

    // Assert the helper matches the tag payload
    expect($fromHelper)->toBe($fromTag);

    // Assert blank codes yield an empty string sentinel
    expect(SchemaLanguage::jsonLdForSingleLanguageCode('   ', 'bcp47'))->toBe('');
});

it('memoizes the json ld for single language code helper per request', function (): void {
    // Resolve the same BCP 47 code twice in one request
    $first = SchemaLanguage::jsonLdForSingleLanguageCode(
        'en',
        'bcp47'
    );
    $second = SchemaLanguage::jsonLdForSingleLanguageCode(
        'en',
        'bcp47'
    );

    // Assert identical payloads (including shared array identity when memoized)
    expect($second)->toBe($first);

    // Read the private request-cache attribute name via reflection
    $reflection = new ReflectionClass(SchemaLanguage::class);
    $attrName = $reflection->getConstant('REQUEST_LANGUAGE_JSONLD_CACHE_ATTRIBUTE');

    // Assert one memo key exists for the duplicate resolutions
    $bag = request()->attributes->get(\is_string($attrName) ? $attrName : '');
    expect($bag)->toBeArray();
    expect($bag)->toHaveCount(1);
});

/**
 * The tag's raw output for params built without Parameters::make().
 *
 * make(), the route setParameters() takes, already unwraps a top-level Value and
 * converts some strings, so the tag's own handling is reached only by params
 * built directly.
 *
 * @param  array<string, mixed>  $parameters
 */
function languageFromParams(array $parameters): string
{
    $tag = new SchemaLanguage;
    $tag->setContext([]);
    $tag->params = new Parameters($parameters);

    return $tag->index();
}

it('emits the full Language node for a bcp47 code', function (): void {
    expect(languageFromParams(['codes' => 'en']))
        ->toBe('{"@type":"Language","name":"English","alternateName":"en"}');
});

it('emits the full Language node for an iso639 code', function (): void {
    expect(languageFromParams(['codes' => 'eng', 'standard' => 'iso639']))
        ->toBe('{"@type":"Language","name":"English","alternateName":"eng"}');
});

it('falls back to text for an unknown iso639 code', function (): void {
    expect(languageFromParams(['codes' => 'zz-not-iso', 'standard' => 'iso639']))
        ->toBe('"zz-not-iso"');
});

it('emits nothing when no codes are given', function (mixed $codes): void {
    expect(languageFromParams(['codes' => $codes]))->toBe('');
})->with([
    'absent' => [null],
    'empty string' => [''],
    'false' => [false],
    'integer' => [5],
    'empty list' => [[]],
    'blank string' => ['   '],
    'only delimiters and blanks' => [' , ,  '],
    'list of blanks and non-strings' => [['  ', 5, null]],
]);

it('emits nothing for blank codes split on a custom delimiter', function (): void {
    expect(languageFromParams(['codes' => '  |  ', 'delimiter' => '|']))->toBe('');
});

it('unwraps codes, delimiter and standard passed inside a Value', function (): void {
    expect(languageFromParams([
        'codes' => new Value('eng|fra'),
        'delimiter' => new Value('|'),
        'standard' => new Value('iso639'),
    ]))->toBe('[{"@type":"Language","name":"English","alternateName":"eng"},{"@type":"Language","name":"French","alternateName":"fra"}]');
});

it('unwraps Value elements of a codes list and trims them', function (): void {
    expect(languageFromParams(['codes' => [new Value(' en '), '  ', ' es']]))
        ->toBe('[{"@type":"Language","name":"English","alternateName":"en"},{"@type":"Language","name":"Spanish, Castilian","alternateName":"es"}]');
});

it('de-duplicates codes in first-seen order', function (mixed $codes): void {
    expect(languageFromParams(['codes' => $codes]))
        ->toBe('[{"@type":"Language","name":"Spanish, Castilian","alternateName":"es"},{"@type":"Language","name":"English","alternateName":"en"}]');
})->with([
    'list' => [['es', 'en', 'es', 'en']],
    'string' => ['es,en,,es, en'],
]);

it('collapses duplicates of one code to a single node', function (): void {
    expect(languageFromParams(['codes' => 'en, en']))
        ->toBe('{"@type":"Language","name":"English","alternateName":"en"}');
});

it('falls back to the comma for a delimiter that is empty or not a string', function (mixed $delimiter): void {
    expect(languageFromParams(['codes' => 'en,es', 'delimiter' => $delimiter]))
        ->toBe('[{"@type":"Language","name":"English","alternateName":"en"},{"@type":"Language","name":"Spanish, Castilian","alternateName":"es"}]');
})->with([
    'empty' => [''],
    'integer' => [5],
]);

it('reads the standard case-insensitively, trimmed, and through its alias', function (string $standard): void {
    expect(languageFromParams(['codes' => 'eng', 'standard' => $standard]))
        ->toBe('{"@type":"Language","name":"English","alternateName":"eng"}');
})->with([
    'upper case' => ['ISO639'],
    'padded' => ['  iso639  '],
    'hyphenated alias' => ['iso-639'],
]);

it('defaults to bcp47 for a standard that is not a string', function (): void {
    expect(languageFromParams(['codes' => 'en', 'standard' => 5]))
        ->toBe('{"@type":"Language","name":"English","alternateName":"en"}');
});

it('keeps non-ASCII characters and slashes unescaped', function (): void {
    expect(languageFromParams(['codes' => 'café/x']))->toBe('"café/x"');
});

it('emits nothing when the payload cannot be encoded as JSON', function (): void {
    expect(languageFromParams(['codes' => "bad\xB1code"]))->toBe('');
});

it('returns the empty string for a blank code from the single-code helper, in either standard', function (string $standard): void {
    expect(SchemaLanguage::jsonLdForSingleLanguageCode('   ', $standard))->toBe('');
})->with(['bcp47', 'iso639']);

it('keys the single-code memo by trimmed code and standard', function (): void {
    expect(SchemaLanguage::jsonLdForSingleLanguageCode(' eng ', 'iso639'))
        ->toBe(['@type' => 'Language', 'name' => 'English', 'alternateName' => 'eng']);
    expect(SchemaLanguage::jsonLdForSingleLanguageCode('eng', 'bcp47'))->toBe('eng');
    expect(SchemaLanguage::jsonLdForSingleLanguageCode('es', 'bcp47'))
        ->toBe(['@type' => 'Language', 'name' => 'Spanish, Castilian', 'alternateName' => 'es']);

    $attrName = new ReflectionClass(SchemaLanguage::class)->getConstant('REQUEST_LANGUAGE_JSONLD_CACHE_ATTRIBUTE');
    $bag = request()->attributes->get(\is_string($attrName) ? $attrName : '');

    // Code and standard are joined by the record-separator byte
    $sep = "\x1e";

    expect(array_keys(\is_array($bag) ? $bag : []))->toBe(["eng{$sep}iso639", "eng{$sep}bcp47", "es{$sep}bcp47"]);
});

it('de-duplicates by exact code, so codes that only compare equal loosely both stay', function (mixed $codes): void {
    expect(languageFromParams(['codes' => $codes]))->toBe('["1","01"]');
})->with([
    'list' => [['1', '01']],
    'string' => ['1,01'],
]);
