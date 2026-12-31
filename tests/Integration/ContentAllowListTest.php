<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Statamic\Facades\Antlers;
use Statamic\Modifiers\Modifier;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Schema\ServiceProvider;

/**
 * What the add-on lets schema templates call.
 *
 * Statamic parses a schema template as user content, where a tag or modifier it
 * does not list prints nothing and leaves only a log entry. Its `@default` entry
 * covers a host's own classes but not an add-on's, so a tag that moves here from
 * a site falls off the list unless the provider adds it (#152).
 *
 * @command  vendor/bin/pest tests/Integration/ContentAllowListTest.php
 */

/**
 * The tags that content may not call, each with the reason.
 */
const TAGS_KEPT_OUT_OF_CONTENT = [
    'schema_ld_json' => 'Prints the whole graph of a page from its layout, and is the tag that parses the templates.',
];

/**
 * Every tag or modifier name the add-on registers from a directory, aliases included.
 *
 * @param  string  $directory  `Tags` or `Modifiers`.
 * @param  class-string  $base  The Statamic class each one extends.
 * @return list<string>
 */
function registeredNames(string $directory, string $base): array
{
    $names = [];

    foreach (glob(__DIR__.'/../../src/'.$directory.'/*.php') ?: [] as $file) {
        $class = 'UAMSWeb\\Aether\\Schema\\'.$directory.'\\'.basename($file, '.php');

        // Read the names Statamic registers the class under
        if (is_subclass_of($class, $base)) {
            foreach ([$class::handle(), ...mustBeArray($class::aliases(), 'the aliases of '.$class)] as $name) {
                $names[] = mustBeString($name, 'a name of '.$class);
            }
        }
    }

    return $names;
}

/**
 * One of Statamic's content allow lists, as the booted add-on leaves it.
 *
 * @param  string  $key  The list's key under `statamic.antlers`.
 * @return list<string>
 */
function allowedInContent(string $key): array
{
    return array_values(array_filter(Arr::wrap(config('statamic.antlers.'.$key)), is_string(...)));
}

it('allows every tag in content, or names it as kept out', function (): void {
    $names = registeredNames('Tags', Tags::class);
    $allowed = allowedInContent('allowedContentTags');

    // Statamic checks a tag as `handle:method`
    $refused = array_values(array_filter($names, static fn (string $name): bool => ! Str::is($allowed, $name.':index')));

    expect($names)->toContain('schema_place', 'schema_object_tag')
        ->and($refused)->toBe(array_keys(TAGS_KEPT_OUT_OF_CONTENT));
});

it('allows every modifier in content', function (): void {
    $names = registeredNames('Modifiers', Modifier::class);

    expect($names)->toContain('digital_source_type_value_schema')
        ->and(array_diff($names, allowedInContent('allowedContentModifiers')))->toBe([]);
});

it('gives the same output in user content as in a trusted template', function (string $template, array $context, string $expected): void {
    $untrusted = trim((string) Antlers::parse($template, $context, false));

    expect($untrusted)->toContain($expected)
        ->and($untrusted)->toBe(trim((string) Antlers::parse($template, $context, true)));
})->with([
    'schema_administrative_areas' => ['{{ schema_administrative_areas :areas="areas" }}', ['areas' => ['Pine Bluff']], '"name":"Pine Bluff"'],
    'schema_amenity_features' => ['{{ schema_amenity_features :wheelchair_restroom="wheelchair_restroom" }}', ['wheelchair_restroom' => true], 'LocationFeatureSpecification'],
    'schema_geo_coordinates' => ['{{ schema_geo_coordinates latitude="34.7492719" longitude="-92.3204" }}', [], '"latitude":34.7492719'],
    'schema_language' => ['{{ schema_language codes="en" standard="bcp47" }}', [], 'Language'],
    'schema_languages' => ['{{ schema_languages :languages="languages" }}', ['languages' => ['en']], 'Language'],
    'schema_location_contact_points' => ['{{ schema_location_contact_points :appointment_enabled="on" :phone_appointment_new="new" }}', ['on' => true, 'new' => '501-555-0001'], '501-555-0001'],
    'schema_location_identifiers' => ['{{ schema_location_identifiers :ahaid="ahaid" }}', ['ahaid' => '1234567'], '1234567'],
    'schema_medical_codes' => ['{{ schema_medical_codes :codes="codes" }}', ['codes' => [['codingsystem' => 'MeSH', 'codevalue' => 'D003924']]], 'D003924'],
    'schema_object' => ['{{ schema_object type="Person" :properties="person" }}', ['person' => ['name' => 'John Smith']], 'John Smith'],
    'schema_object_tag' => ['{{ schema_object_tag type="Person" :properties="person" }}', ['person' => ['name' => 'John Smith']], 'John Smith'],
    'schema_org_term_uris' => ['{{ schema_org_term_uris :terms="terms" }}', ['terms' => ['Cardiovascular']], 'https://schema.org/Cardiovascular'],
    'schema_payment_methods' => ['{{ schema_payment_methods :methods="methods" }}', ['methods' => ['cash']], 'https://schema.org/Cash'],
    'schema_place' => ['{{ schema_place street_address="4301 W. Markham St." }}', [], '4301 W. Markham St.'],
    'schema_pronounceable_text' => ['{{ schema_pronounceable_text in_language="en" phonetic_text="ʃɪˈvɔːn" speech_to_text_markup="IPA" text_value="Siobhan" }}', [], 'Siobhan'],
    'schema_pronouns' => ['{{ schema_pronouns name="he/him" nominative="he" accusative="him" }}', [], 'he/him'],
    'digital_source_type_value_schema' => ['{{ source | digital_source_type_value_schema }}', ['source' => ['preset' => 'humanEdits_foo']], 'https://schema.org/MinorHumanEditsDigitalSource'],
]);

it('leaves a tag or modifier the host blocks in content blocked', function (string $key, string $blocked, string $template, array $context): void {
    config()->set('statamic.antlers.'.$key, [$blocked]);

    expect(trim((string) Antlers::parse($template, $context, false)))->not->toContain('schema.org');
})->with([
    'a tag' => ['guardedContentTags', 'schema_org_term_uris:*', '{{ schema_org_term_uris :terms="terms" }}', ['terms' => ['Cardiovascular']]],
    'a modifier' => ['guardedContentModifiers', 'digital_source_type_value_schema', '{{ source | digital_source_type_value_schema }}', ['source' => ['preset' => 'humanEdits_foo']]],
]);

it('adds its modifiers after the ones the host lists, once', function (array|string|null $listed, array $expected): void {
    config()->set('statamic.antlers.allowedContentModifiers', $listed);
    $provider = new ServiceProvider(app());

    new ReflectionMethod($provider, 'allowContentModifiers')->invoke($provider);

    expect(config('statamic.antlers.allowedContentModifiers'))->toBe($expected);
})->with([
    'nothing listed' => [null, ['@default', 'digital_source_type_value_schema']],
    'a single string' => ['upper', ['upper', 'digital_source_type_value_schema']],
    'a list with keys' => [['named' => 'upper'], ['upper', 'digital_source_type_value_schema']],
    'already listed' => [['digital_source_type_value_schema', '@default'], ['digital_source_type_value_schema', '@default']],
]);
