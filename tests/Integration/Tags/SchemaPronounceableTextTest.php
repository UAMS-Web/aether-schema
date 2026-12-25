<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\Value;
use Statamic\Fields\Values;
use UAMSWeb\Aether\Schema\Tags\SchemaPronounceableText;

/**
 * Unit tests for the `schema_pronounceable_text` Antlers tag.
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaPronounceableTextTest.php
 */
it('phonetic emits an ipa object and its derived ssml sibling', function (): void {
    // Parse the pronounceable text tag with phonetic and language context
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text in_language="en" phonetic_text="ʃɪˈvɔːn" speech_to_text_markup="IPA" text_value="Siobhan" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert one IPA object and one SSML object derived from the same input
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(2);

    // Assert the IPA fields
    expect(data_get($decoded, '0.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '0.textValue'))->toBe('Siobhan');
    expect(data_get($decoded, '0.speechToTextMarkup'))->toBe('IPA');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/ʃɪˈvɔːn/');
    expect(data_get($decoded, '0.inLanguage.@type'))->toBe('Language');
    expect(data_get($decoded, '0.inLanguage.alternateName'))->toBe('en');

    // Assert the SSML sibling carries the same text and language
    expect(data_get($decoded, '1.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '1.textValue'))->toBe('Siobhan');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
    expect(data_get($decoded, '1.inLanguage.@type'))->toBe('Language');
    expect(data_get($decoded, '1.inLanguage.alternateName'))->toBe('en');

    // Assert the SSML document wraps the surface text in an IPA phoneme
    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="ʃɪˈvɔːn">Siobhan</phoneme></speak>'
    );

    // Assert the SSML phoneme carries the IPA WITHOUT the slash wrapping
    expect(data_get($decoded, '1.phoneticText'))->not->toContain('/ʃɪˈvɔːn/');
});

it('a non-ipa markup emits one object and derives no ssml', function (): void {
    // Parse the tag with an alphabet SSML cannot be derived from
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text phonetic_text="dZAS" speech_to_text_markup="X-SAMPA" text_value="Josh" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the input's own form is emitted alone
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(1);
    expect(data_get($decoded, '0.speechToTextMarkup'))->toBe('X-SAMPA');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/dZAS/');
});

it('ssml derivation escapes the attribute and the surface text', function (): void {
    // Parse with characters that would otherwise break the SSML XML
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :text_value="tv" :phonetic_text="pt" }}',
        [
            'pt' => '"x"',
            'tv' => 'A & B',
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the quote cannot terminate the ph attribute early
    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="&quot;x&quot;">A &amp; B</phoneme></speak>'
    );

    // Assert the SSML document still parses as XML after escaping
    $ssml = data_get($decoded, '1.phoneticText');
    expect($ssml)->toBeString();
    expect(simplexml_load_string(is_string($ssml) ? $ssml : ''))->not->toBeFalse();
});

it('language standard iso639', function (): void {
    // Parse the tag with an ISO 639-3 code and matching standard
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text text_value="Hi" in_language="eng" phonetic_text="haɪ" language_standard="iso639" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert Language node uses the stored ISO code as alternateName
    expect(data_get($decoded, '0.inLanguage.@type'))->toBe('Language');
    expect(data_get($decoded, '0.inLanguage.alternateName'))->toBe('eng');
});

it('empty text value outputs empty string', function (): void {
    // Parse the tag with an empty text value
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text text_value="" phonetic_text="x" in_language="en" }}',
        [],
        true
    );

    // Assert the template produced nothing
    expect($output)->toBe('');
});

it('a single pairs row with blank text outputs an empty string', function (): void {
    // Parse the tag with one associative pairs row whose surface text is blank
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="pairs" in_language="en" }}',
        ['pairs' => ['text' => '   ', 'phonetic_text' => 'x']],
        true
    );

    // Assert the template produced nothing
    expect($output)->toBe('');
});

it('no phonetic or markup emits json string', function (): void {
    // Parse the tag without phonetic or markup (in_language ignored for Text)
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text text_value="Hello" in_language="en" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the payload is a plain string, not a PronounceableText object
    expect($decoded)->toBe('Hello');
});

it('markup without phonetic emits json text string', function (): void {
    // Parse the tag with markup only (no phonetic; markup does not force structure)
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text text_value="Hello" speech_to_text_markup="IPA" in_language="en" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the payload is a plain string, not a PronounceableText object
    expect($decoded)->toBe('Hello');
});

it('unknown language code uses text fallback', function (): void {
    // Parse the tag with an unknown BCP 47 code
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text text_value="Hi" in_language="__bad__" phonetic_text="hʌɪ" }}',
        [],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert both derived objects carry the Text fallback language
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.inLanguage'))->toBe('__bad__');
    expect(data_get($decoded, '1.inLanguage'))->toBe('__bad__');
});

it('bound values in text and phonetic', function (): void {
    // Parse the tag with bound values so quotes and ampersands are literal
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :text_value="tv" :phonetic_text="pt" in_language="en" }}',
        [
            'pt' => '"x"',
            'tv' => 'A & B',
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the IPA object carries surface text and phonetic unescaped
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.textValue'))->toBe('A & B');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/"x"/');

    // Assert the SSML sibling escapes both for XML while textValue does not
    expect(data_get($decoded, '1.textValue'))->toBe('A & B');
    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="&quot;x&quot;">A &amp; B</phoneme></speak>'
    );
});

it('identical tag calls in one parse use request cache', function (): void {
    // Repeat the same pronounceable tag so only one cache entry is needed
    $tagRepeated = str_repeat(
        '{{ schema_pronounceable_text text_value="Welch" phonetic_text="wɛlʧ" in_language="en_US" }}',
        4
    );

    // Render the template so the tag runs multiple times
    Antlers::parse(
        $tagRepeated,
        [],
        true
    );

    // Read the private request-cache attribute name via reflection
    $reflection = new ReflectionClass(SchemaPronounceableText::class);
    $attrName = $reflection->getConstant('REQUEST_CACHE_ATTRIBUTE');

    // Assert the constant is the expected string before using it as a key
    expect($attrName)->toBeString();

    // Read the memo table from the current request
    $cache = request()->attributes->get(is_string($attrName) ? $attrName : '');

    // Assert one memo key covers all four invocations
    expect($cache)->toBeArray();
    expect($cache)->toHaveCount(1);
});

it('pairs text is stripped and sanitized', function (): void {
    // Bind HTML and an ampersand so tags are removed and entities escaped
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="row" }}',
        [
            'row' => [
                'phonetic_text' => 'fu',
                'text' => '<em>Tom</em> & Jerry',
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert strip_tags removed markup and sanitize escaped the ampersand
    expect(data_get($decoded, '0.textValue'))->toBe('Tom &amp; Jerry');
});

it('pairs only markup row is skipped', function (): void {
    // First row strips to empty; second row remains
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="rows" }}',
        [
            'rows' => [
                [
                    'text' => '<p></p>',
                ],
                [
                    'phonetic_text' => 'ɛks',
                    'text' => 'X',
                ],
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert only the non-empty row survives, as its IPA and SSML pair
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.textValue'))->toBe('X');
    expect(data_get($decoded, '0.speechToTextMarkup'))->toBe('IPA');
    expect(data_get($decoded, '1.textValue'))->toBe('X');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
});

it('pairs single associative row', function (): void {
    // Bind one map so the tag reads text/phonetic from a single structure
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="row" in_language="en" }}',
        [
            'row' => [
                'phonetic_text' => 'fu',
                'text' => 'foo',
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert the same IPA-plus-SSML pair as flat parameters produce
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '0.textValue'))->toBe('foo');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/fu/');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="fu">foo</phoneme></speak>'
    );
});

it('pairs list emits two pronounceable objects', function (): void {
    // Bind two rows for one tag invocation
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="rows" in_language="en" }}',
        [
            'rows' => [
                [
                    'phonetic_text' => 'fu',
                    'text' => 'foo',
                ],
                [
                    'phonetic_text' => 'bɑr',
                    'text' => 'bar',
                ],
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert two pronounceable objects in order
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(4);
    expect(data_get($decoded, '0.textValue'))->toBe('foo');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/fu/');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
    expect(data_get($decoded, '2.textValue'))->toBe('bar');
    expect(data_get($decoded, '2.phoneticText'))->toBe('/bɑr/');
    expect(data_get($decoded, '3.speechToTextMarkup'))->toBe('SSML');

    // Assert each row's SSML sibling follows its own IPA object, in order
    expect(data_get($decoded, '1.textValue'))->toBe('foo');
    expect(data_get($decoded, '3.textValue'))->toBe('bar');
});

it('pairs row accepts text value key', function (): void {
    // Use text_value inside the pair map instead of text
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="row" phonetic_text="ignored" }}',
        [
            'row' => [
                'phonetic_text' => 'haɪ',
                'text_value' => 'Hi',
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert flat phonetic_text on the tag was ignored in pairs mode
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.textValue'))->toBe('Hi');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/haɪ/');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
});

it('pairs single row without phonetic emits json string', function (): void {
    // Omit phonetic_text on the single row map
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="row" }}',
        [
            'row' => [
                'text' => 'Hello',
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert plain string output
    expect($decoded)->toBe('Hello');
});

it('pairs mixed text and pronounceable fragments', function (): void {
    // First row has no phonetic; second has IPA
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="rows" in_language="en" }}',
        [
            'rows' => [
                [
                    'text' => 'plain',
                ],
                [
                    'phonetic_text' => 'aɪ',
                    'text' => 'eye',
                ],
            ],
        ],
        true
    );

    // Decode JSON from the tag output
    $decoded = json_decode($output, true);

    // Assert string then object ordering
    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(3);
    expect(data_get($decoded, '0'))->toBe('plain');
    expect(data_get($decoded, '1.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '1.textValue'))->toBe('eye');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('IPA');

    // Assert the plain Text row gains no SSML sibling, only the phonetic row
    expect(data_get($decoded, '2.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '2.speechToTextMarkup'))->toBe('SSML');
});

it('pairs empty list outputs empty string', function (): void {
    // Pass an empty list with pairs bound so the pairs branch runs
    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="rows" }}',
        [
            'rows' => [],
        ],
        true
    );

    // Assert nothing is emitted
    expect($output)->toBe('');
});

it('identical pairs tag calls use request cache', function (): void {
    // Repeat the same pairs tag so only one cache entry is needed
    $rows = [
        [
            'phonetic_text' => 'wɛlʧ',
            'text' => 'Welch',
        ],
    ];
    $tagRepeated = str_repeat(
        '{{ schema_pronounceable_text :pairs="rows" in_language="en_US" }}',
        3
    );

    // Render the template so the tag runs multiple times
    Antlers::parse(
        $tagRepeated,
        [
            'rows' => $rows,
        ],
        true
    );

    // Read the private request-cache attribute name via reflection
    $reflection = new ReflectionClass(SchemaPronounceableText::class);
    $attrName = $reflection->getConstant('REQUEST_CACHE_ATTRIBUTE');

    // Assert the constant is the expected string before using it as a key
    expect($attrName)->toBeString();

    // Read the memo table from the current request
    $cache = request()->attributes->get(is_string($attrName) ? $attrName : '');

    // Assert one memo key covers all three invocations
    expect($cache)->toBeArray();
    expect($cache)->toHaveCount(1);
});

it('pairs accepts values row objects', function (): void {
    $rows = [
        new Values([
            'text' => 'Josh',
            'phonetic_text' => 'dʒɑʃ',
            'id' => null,
        ]),
    ];

    $output = (string) Antlers::parse(
        '{{ schema_pronounceable_text :pairs="rows" in_language="en_US" speech_to_text_markup="IPA" }}',
        [
            'rows' => $rows,
        ],
        true
    );

    $decoded = json_decode($output, true);

    expect($decoded)->toBeArray();
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0.@type'))->toBe('PronounceableText');
    expect(data_get($decoded, '0.textValue'))->toBe('Josh');
    expect(data_get($decoded, '0.phoneticText'))->toBe('/dʒɑʃ/');
    expect(data_get($decoded, '1.speechToTextMarkup'))->toBe('SSML');
    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="dʒɑʃ">Josh</phoneme></speak>'
    );
});

// --- Direct calls (mutation) -------------------------------------------------
//
// Parameters::make() unwraps one `Value` level and turns the string 'true'
// into `true`, so a nested `Value` and a non-string value reach the tag only
// through a direct call.

/**
 * Run the tag directly with the given parameters and return its raw output.
 *
 * @param  array<string, mixed>  $params
 */
function pronounceableDirect(array $params): string
{
    $tag = app(SchemaPronounceableText::class);
    $tag->setContext([]);
    $tag->setParameters($params);

    return $tag->index();
}

/**
 * Decode a JSON array output of the tag.
 *
 * @return array<int, mixed>
 */
function pronounceableDecoded(string $output): array
{
    $decoded = json_decode($output, true);

    expect($decoded)->toBeArray();

    /** @var array<int, mixed> $decoded */
    return $decoded;
}

// unwrapParam(): the `$raw instanceof Value` unwrap.
it('unwraps a nested Value text value', function (): void {
    expect(pronounceableDirect([
        'text_value' => new Value(new Value('Siobhan')),
    ]))->toBe('"Siobhan"');
});

// index(): the `$standardRaw instanceof Value` unwrap of language_standard.
it('unwraps a nested Value language standard', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Hi',
        'phonetic_text' => 'haɪ',
        'in_language' => 'eng',
        'language_standard' => new Value(new Value('iso639')),
    ]));

    expect(data_get($decoded, '0.inLanguage'))->toBe([
        '@type' => 'Language',
        'name' => 'English',
        'alternateName' => 'eng',
    ]);
});

// computeOutput(): a text value that is not a string emits nothing.
it('emits nothing for a non-string text value', function (): void {
    expect(pronounceableDirect(['text_value' => 123]))->toBe('');
});

// computeOutput(): the text value is trimmed.
it('trims the text value', function (): void {
    expect(pronounceableDirect(['text_value' => '  Siobhan  ']))->toBe('"Siobhan"');
});

// computeOutput(): a text value that is blank after trim emits nothing.
it('emits nothing for a blank text value', function (): void {
    expect(pronounceableDirect([
        'text_value' => '   ',
        'phonetic_text' => 'x',
    ]))->toBe('');
});

// computeOutput(): the phonetic text is trimmed before the slashes are added.
it('trims the phonetic text', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => '  dʒɑʃ  ',
    ]));

    expect(data_get($decoded, '0.phoneticText'))->toBe('/dʒɑʃ/');
});

// markupHint(): the markup is trimmed, so a padded IPA still derives SSML.
it('trims the speech-to-text markup', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => 'dʒɑʃ',
        'speech_to_text_markup' => '  IPA  ',
    ]));

    expect(array_column($decoded, 'speechToTextMarkup'))->toBe(['IPA', 'SSML']);
});

// pairFragments(): the markup is upper-cased.
it('upper-cases the speech-to-text markup', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => 'dZAS',
        'speech_to_text_markup' => 'x-sampa',
    ]));

    expect(array_column($decoded, 'speechToTextMarkup'))->toBe(['X-SAMPA']);
});

// resolveInLanguage(): a language that is not a string is omitted.
it('omits inLanguage for a non-string language', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => 'dʒɑʃ',
        'in_language' => ['en'],
    ]));

    expect($decoded[0])->not->toHaveKey('inLanguage');
});

// basePronounceableNode(): a blank language resolves to an empty Text string,
// which is omitted.
it('omits inLanguage for a blank language', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => 'dʒɑʃ',
        'in_language' => '   ',
    ]));

    expect($decoded[0])->not->toHaveKey('inLanguage');
});

// basePronounceableNode(): no language omits the property.
it('omits inLanguage when no language is given', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Josh',
        'phonetic_text' => 'dʒɑʃ',
    ]));

    expect($decoded[0])->not->toHaveKey('inLanguage')
        ->and($decoded[1])->not->toHaveKey('inLanguage');
});

// ssmlPhonemeFromIpa(): an apostrophe in the surface text is escaped for XML.
it('escapes an apostrophe in the ssml surface text', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => "O'Brien",
        'phonetic_text' => 'ʃɪˈvɔːn',
    ]));

    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="ʃɪˈvɔːn">O&apos;Brien</phoneme></speak>'
    );
});

// ssmlPhonemeFromIpa(): existing entities are not encoded twice.
it('does not double-encode entities in the ssml document', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'A &amp; B',
        'phonetic_text' => 'a&amp;b',
    ]));

    expect(data_get($decoded, '1.phoneticText'))->toBe(
        '<speak><phoneme alphabet="ipa" ph="a&amp;b">A &amp; B</phoneme></speak>'
    );
});

// encodeFragments(): a plain Text string keeps slashes and Unicode unescaped.
it('emits a plain Text string with unescaped slashes and unicode', function (): void {
    expect(pronounceableDirect(['text_value' => 'A/B é']))->toBe('"A/B é"');
});

// encodeFragments(): a PronounceableText array keeps slashes and Unicode unescaped.
it('emits a pronounceable array with unescaped slashes and unicode', function (): void {
    $raw = pronounceableDirect([
        'text_value' => 'A/B',
        'phonetic_text' => 'ʃ',
        'speech_to_text_markup' => 'X-SAMPA',
    ]);

    expect($raw)->toBe('[{"@type":"PronounceableText","textValue":"A/B","speechToTextMarkup":"X-SAMPA","phoneticText":"/ʃ/"}]');
});

// cacheKeyFromUnwrappedInputs(): a value JSON cannot encode fails at the cache
// key, before any output is encoded.
it('throws on a text value that is not valid utf-8', function (): void {
    pronounceableDirect(['text_value' => "Jos\xFF"]);
})->throws(JsonException::class);

// --- Request cache keys (mutation) ---------------------------------------------
//
// Two calls in one request that differ in one parameter must not share a
// cache entry, or the second returns the first call's output.

it('keys the flat request cache on the text value', function (): void {
    pronounceableDirect(['text_value' => 'Ann']);

    expect(pronounceableDirect(['text_value' => 'Bea']))->toBe('"Bea"');
});

it('keys the flat request cache on the phonetic text', function (): void {
    pronounceableDirect(['text_value' => 'Ann', 'phonetic_text' => 'æn']);

    $decoded = pronounceableDecoded(pronounceableDirect(['text_value' => 'Ann', 'phonetic_text' => 'ɑn']));

    expect(data_get($decoded, '0.phoneticText'))->toBe('/ɑn/');
});

it('keys the flat request cache on the markup', function (): void {
    pronounceableDirect(['text_value' => 'Ann', 'phonetic_text' => 'an', 'speech_to_text_markup' => 'IPA']);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Ann', 'phonetic_text' => 'an', 'speech_to_text_markup' => 'X-SAMPA',
    ]));

    expect(array_column($decoded, 'speechToTextMarkup'))->toBe(['X-SAMPA']);
});

it('keys the flat request cache on the language', function (): void {
    pronounceableDirect(['text_value' => 'Ann', 'phonetic_text' => 'æn', 'in_language' => 'en']);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Ann', 'phonetic_text' => 'æn', 'in_language' => 'es',
    ]));

    expect(data_get($decoded, '0.inLanguage.alternateName'))->toBe('es');
});

it('keys the flat request cache on the language standard', function (): void {
    pronounceableDirect([
        'text_value' => 'Ann', 'phonetic_text' => 'æn', 'in_language' => 'eng', 'language_standard' => 'bcp47',
    ]);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'text_value' => 'Ann', 'phonetic_text' => 'æn', 'in_language' => 'eng', 'language_standard' => 'iso639',
    ]));

    expect(data_get($decoded, '0.inLanguage.@type'))->toBe('Language');
});

it('keys the pairs request cache on the rows', function (): void {
    pronounceableDirect(['pairs' => [['text' => 'Ann', 'phonetic_text' => 'æn']]]);

    $decoded = pronounceableDecoded(pronounceableDirect(['pairs' => [['text' => 'Bea', 'phonetic_text' => 'bi']]]));

    expect(data_get($decoded, '0.textValue'))->toBe('Bea');
});

it('keys the pairs request cache on the markup', function (): void {
    pronounceableDirect(['pairs' => [['text' => 'Ann', 'phonetic_text' => 'an']], 'speech_to_text_markup' => 'IPA']);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Ann', 'phonetic_text' => 'an']], 'speech_to_text_markup' => 'X-SAMPA',
    ]));

    expect(array_column($decoded, 'speechToTextMarkup'))->toBe(['X-SAMPA']);
});

it('keys the pairs request cache on the language', function (): void {
    pronounceableDirect(['pairs' => [['text' => 'Ann', 'phonetic_text' => 'æn']], 'in_language' => 'en']);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Ann', 'phonetic_text' => 'æn']], 'in_language' => 'es',
    ]));

    expect(data_get($decoded, '0.inLanguage.alternateName'))->toBe('es');
});

it('keys the pairs request cache on the language standard', function (): void {
    pronounceableDirect([
        'pairs' => [['text' => 'Ann', 'phonetic_text' => 'æn']], 'in_language' => 'eng', 'language_standard' => 'bcp47',
    ]);

    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Ann', 'phonetic_text' => 'æn']], 'in_language' => 'eng', 'language_standard' => 'iso639',
    ]));

    expect(data_get($decoded, '0.inLanguage.@type'))->toBe('Language');
});

// --- Pairs input shapes (mutation) ---------------------------------------------

// normalizePairsList(): a single row passed as a `Values` set.
it('reads a single pairs row passed as a Values set', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => new Values(['text' => 'Josh', 'phonetic_text' => 'dZAS']),
        'speech_to_text_markup' => 'X-SAMPA',
    ]));

    expect(data_get($decoded, '0.textValue'))->toBe('Josh');
});

// normalizePairsList(): a pairs value that is not an array emits nothing.
it('emits nothing for a pairs value that is not an array', function (): void {
    expect(pronounceableDirect(['pairs' => 'Josh']))->toBe('');
});

// normalizePairsList(): a `Value`-wrapped row inside the list is unwrapped.
it('unwraps a Value row inside the pairs list', function (): void {
    expect(pronounceableDirect([
        'pairs' => [new Value(['text' => 'Josh'])],
    ]))->toBe('"Josh"');
});

// normalizePairsList(): a row that is not an array is skipped and the rows
// after it are still read.
it('skips a non-array pairs row and reads the rows after it', function (): void {
    expect(pronounceableDirect([
        'pairs' => ['junk', ['text' => 'Josh']],
    ]))->toBe('"Josh"');
});

// computeOutputFromPairs(): a list whose rows all normalize away emits nothing.
it('emits nothing when every pairs row lacks text', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => ''], ['phonetic_text' => 'x']],
    ]))->toBe('');
});

// normalizeOnePairRow(): a `Value`-wrapped surface text is unwrapped.
it('unwraps a Value surface text in a pairs row', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => new Value('Josh')]],
    ]))->toBe('"Josh"');
});

// normalizeOnePairRow(): a surface text that is not a string skips the row.
it('skips a pairs row whose text is not a string', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => 123]],
    ]))->toBe('');
});

// normalizeOnePairRow(): the surface text is trimmed.
it('trims the surface text of a pairs row', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => '  Josh  ']],
    ]))->toBe('"Josh"');
});

// normalizeOnePairRow(): a row whose text is empty after stripping tags is skipped.
it('skips a pairs row whose text is only markup', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => '<b></b>']],
    ]))->toBe('');
});

// normalizeOnePairRow(): a `Value`-wrapped phonetic text is unwrapped.
it('unwraps a Value phonetic text in a pairs row', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Josh', 'phonetic_text' => new Value('dZAS')]],
        'speech_to_text_markup' => 'X-SAMPA',
    ]));

    expect(data_get($decoded, '0.phoneticText'))->toBe('/dZAS/');
});

// normalizeOnePairRow(): the phonetic text is trimmed.
it('trims the phonetic text of a pairs row', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Josh', 'phonetic_text' => '  dZAS  ']],
        'speech_to_text_markup' => 'X-SAMPA',
    ]));

    expect(data_get($decoded, '0.phoneticText'))->toBe('/dZAS/');
});

// preparePairsSurfaceText(): existing entities are not encoded twice.
it('does not double-encode entities in pairs surface text', function (): void {
    expect(pronounceableDirect([
        'pairs' => [['text' => 'A &amp; B']],
    ]))->toBe('"A &amp; B"');
});

// preparePairsSurfaceText(): a configured charset that is not a string falls
// back to UTF-8.
it('falls back to UTF-8 when the configured charset is not a string', function (): void {
    config(['statamic.system.charset' => 5]);

    expect(pronounceableDirect([
        'pairs' => [['text' => 'A & B']],
    ]))->toBe('"A &amp; B"');
});

// computeOutputFromPairs(): the language applies to pairs rows.
it('adds inLanguage to pairs rows', function (): void {
    $decoded = pronounceableDecoded(pronounceableDirect([
        'pairs' => [['text' => 'Josh', 'phonetic_text' => 'dZAS']],
        'speech_to_text_markup' => 'X-SAMPA',
        'in_language' => 'en',
    ]));

    expect(data_get($decoded, '0.inLanguage.alternateName'))->toBe('en');
});
