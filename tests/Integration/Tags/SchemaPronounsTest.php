<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Fields\Value;
use UAMSWeb\Aether\Schema\Tags\SchemaPronouns;

/**
 * Unit tests for the `schema_pronouns` Antlers tag (UAMSWeb\Aether\Schema\Tags\SchemaPronouns).
 *
 * @command  vendor/bin/pest tests/Integration/Tags/SchemaPronounsTest.php
 */
it('emits property value array for all slots', function (): void {
    // Parse the tag with every pronoun slot populated.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="he/him" description="English third-person singular masculine pronouns" nominative="he" accusative="him" dependent_possessive="his" independent_possessive="his" reflexive="himself" }}',
        [],
        true
    );

    // Decode JSON from the tag output.
    $decoded = json_decode($output, true);

    // Assert top-level JSON is a list: display name plus five PropertyValues.
    expect($decoded)->toBeArray();
    expect($decoded)->not->toHaveKey('@type');
    expect($decoded)->toHaveCount(6);
    expect(data_get($decoded, '0'))->toBe('he/him');

    // Assert first PropertyValue (nominative).
    expect(data_get($decoded, '1.@type'))->toBe('PropertyValue');
    expect(data_get($decoded, '1.name'))->toBe('nominative');
    expect(data_get($decoded, '1.value'))->toBe('he');
    expect(data_get($decoded, '1.propertyID'))->toBe('https://www.wikidata.org/wiki/Q131105');
    expect(data_get($decoded, '1.description'))->toBe('Nominative case (subject form)');

    // Assert accusative description.
    expect(data_get($decoded, '2.description'))->toBe('Accusative case (object form)');

    // Assert dependent possessive has base description only.
    expect(data_get($decoded, '3.description'))->toBe('Dependent possessive / possessive determiner');

    // Assert reflexive slot (last entry).
    expect(data_get($decoded, '5.@type'))->toBe('PropertyValue');
    expect(data_get($decoded, '5.value'))->toBe('himself');
    expect(data_get($decoded, '5.name'))->toBe('reflexive');
    expect(data_get($decoded, '5.propertyID'))->toBe('https://www.wikidata.org/wiki/Q953129');
});

it('returns plain name when only name is set', function (): void {
    // Parse the tag with only name populated.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="he/him" }}',
        [],
        true
    );

    // Assert output is the name string, not JSON.
    expect($output)->toBe('he/him');
    expect(json_decode($output, true))->toBeNull();
});

it('outputs empty string when no pronoun slots are set', function (): void {
    // Parse the tag with name and description only.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="he/him" description="English masculine" }}',
        [],
        true
    );

    // Assert no JSON array is emitted when every slot is empty.
    expect($output)->toBe('');
});

it('includes only non-empty pronoun slots', function (): void {
    // Parse the tag with a single pronoun slot.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="they/them" nominative="they" }}',
        [],
        true
    );

    // Decode JSON from the tag output.
    $decoded = json_decode($output, true);

    // Assert display name then one PropertyValue (nominative).
    expect($decoded)->toHaveCount(2);
    expect(data_get($decoded, '0'))->toBe('they/them');
    expect(data_get($decoded, '1.@type'))->toBe('PropertyValue');
    expect(data_get($decoded, '1.value'))->toBe('they');
    expect(data_get($decoded, '1.name'))->toBe('nominative');
    expect(data_get($decoded, '1.description'))->toBe('Nominative case (subject form)');
});

it('outputs empty string when name is empty', function (): void {
    // Parse the tag with an empty name.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="" description="x" nominative="a" }}',
        [],
        true
    );

    // Assert the template produced nothing.
    expect($output)->toBe('');
});

it('passes surface forms through without extra encoding', function (): void {
    // Parse the tag with markup in the nominative slot only.
    $output = (string) Antlers::parse(
        '{{ schema_pronouns name="x" nominative="<em>they</em>" }}',
        [],
        true
    );

    // Decode JSON from the tag output.
    $decoded = json_decode($output, true);

    // Assert leading name then PropertyValue value keeps literal markup.
    expect(data_get($decoded, '0'))->toBe('x');
    expect(data_get($decoded, '1.value'))->toBe('<em>they</em>');
});

/**
 * Run the tag directly with the given parameters, bypassing the Antlers parser.
 *
 * @param  array<string, mixed>  $params
 */
function pronounsTagOutput(array $params): string
{
    $tag = new SchemaPronouns;
    $tag->setContext([]);
    $tag->setParameters($params);

    return $tag->index();
}

it('trims the name it emits', function (): void {
    expect(pronounsTagOutput(['name' => '  he/him  ']))->toBe('he/him');
});

it('emits nothing when the name has no text', function (mixed $name): void {
    expect(pronounsTagOutput(['name' => $name, 'nominative' => 'they']))->toBe('');
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'null' => [null],
    'false' => [false],
    'an array' => [['they/them']],
    'an object' => [new stdClass],
]);

it('reads a true name as 1 and a number as its digits', function (): void {
    expect(pronounsTagOutput(['name' => true]))->toBe('1')
        ->and(json_decode(pronounsTagOutput(['name' => 7, 'nominative' => 5]), true))->toBe([
            '7',
            [
                '@type' => 'PropertyValue',
                'name' => 'nominative',
                'propertyID' => 'https://www.wikidata.org/wiki/Q131105',
                'value' => '5',
                'description' => 'Nominative case (subject form)',
            ],
        ]);
});

it('trims each pronoun form and drops one with no text', function (): void {
    $decoded = json_decode(pronounsTagOutput([
        'name' => 'they/them',
        'nominative' => ['they'],
        'accusative' => '  them  ',
        'reflexive' => '   ',
    ]), true);

    expect($decoded)->toBe([
        'they/them',
        [
            '@type' => 'PropertyValue',
            'name' => 'accusative',
            'propertyID' => 'https://www.wikidata.org/wiki/Q146078',
            'value' => 'them',
            'description' => 'Accusative case (object form)',
        ],
    ]);
});

it('keeps the slots after an empty one', function (): void {
    /** @var list<mixed> $decoded */
    $decoded = json_decode(pronounsTagOutput([
        'name' => 'she/her',
        'accusative' => 'her',
        'independent_possessive' => 'hers',
    ]), true);

    expect(array_column(array_slice($decoded, 1), 'name'))->toBe(['accusative', 'independentPossessive']);
});

it('unwraps a Value parameter', function (): void {
    expect(pronounsTagOutput(['name' => new Value('ze/hir')]))->toBe('ze/hir');
});

it('emits the JSON with unescaped slashes and Unicode', function (): void {
    expect(pronounsTagOutput(['name' => 'él', 'nominative' => 'él']))->toBe(
        '["él",{"@type":"PropertyValue","name":"nominative","propertyID":"https://www.wikidata.org/wiki/Q131105","value":"él","description":"Nominative case (subject form)"}]'
    );
});

it('emits nothing when a value cannot be encoded as JSON', function (): void {
    expect(pronounsTagOutput(['name' => 'they/them', 'nominative' => "\xB1\x31"]))->toBe('');
});
