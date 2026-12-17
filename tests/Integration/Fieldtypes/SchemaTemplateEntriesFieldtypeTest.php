<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use Symfony\Component\HttpFoundation\Response;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Tests\Support\SchemaOutputMethod;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    isolateStache();

    $user = mustBe(FileStatamicUser::class, User::make(), 'the acting user');
    $user->id('editor');
    $user->email('editor@example.test');
    $user->makeSuper();
    $user->save();
    actingAs($user);
});

/**
 * The filters the entry picker asks for when it opens on a schema template
 * collection, as the Control Panel requests them.
 *
 * @param  string  $handle  The template collection's handle.
 * @return TestResponse<Response>
 */
function templatePickerFilters(string $handle): TestResponse
{
    // The add-on serves the blueprint for the handle configured when it boots
    Blueprint::addNamespace('collections.'.$handle, \dirname(__DIR__, 3).'/resources/collection-blueprints/schema_objects');
    Collection::make($handle)->save();

    $config = base64_encode((string) json_encode(['type' => 'entries', 'collections' => [$handle]]));

    $url = cp_route('relationship.filters', ['config' => $config]);

    return get(\is_string($url) ? $url : '');
}

/**
 * The collections each `inherit_from` filter of a filters response offers.
 */
function inheritFromFilterCollections(string $body): mixed
{
    preg_match_all('/"handle":"inherit_from".*?"collections":(\[[^\]]*\])/s', $body, $found);

    return array_map(static fn (string $json): mixed => json_decode($json, true), $found[1]);
}

/**
 * The `inherit_from` field of a new entry of a schema template collection, as
 * the Control Panel receives it.
 */
function inheritFromPublishArray(string $handle): mixed
{
    templatePickerFilters($handle)->assertOk();

    $entry = mustBe(StatamicEntry::class, Entry::make(), 'the entry');
    $entry->collection($handle);

    $blueprint = mustBe(FieldsBlueprint::class, $entry->blueprint(), 'the blueprint');

    return mustBe(Field::class, $blueprint->field('inherit_from'), 'the field')->toPublishArray();
}

/**
 * The collections a field of this type answers with.
 *
 * @param  array<string, mixed>  $config  The field's configuration.
 */
function templateEntriesCollections(array $config): mixed
{
    $field = new Field('inherit_from', ['type' => 'schema_template_entries', ...$config]);

    return mustBe(Fieldtype::class, $field->fieldtype(), 'the fieldtype')->config('collections');
}

it('offers the renamed schema template collection in the picker filters', function (): void {
    config(['aether-schema.schema_objects_collection' => 'templates']);

    $response = templatePickerFilters('templates');

    $response->assertOk();

    expect(inheritFromFilterCollections((string) $response->getContent()))->toBe([['templates']]);
});

it('leaves the shipped collection in the picker filters when the setting is unset', function (): void {
    $response = templatePickerFilters('schema_objects');

    $response->assertOk();

    expect(inheritFromFilterCollections((string) $response->getContent()))->toBe([['schema_objects']]);
});

it('sends the renamed collection to the Control Panel', function (): void {
    config(['aether-schema.schema_objects_collection' => 'templates']);

    expect(inheritFromPublishArray('templates'))
        ->toHaveKey('collections', ['templates'])
        ->toHaveKey('type', 'schema_template_entries');
});

it("keeps a field's own collections", function (): void {
    config(['aether-schema.schema_objects_collection' => 'templates']);

    expect(templateEntriesCollections(['collections' => ['schema_objects', 'shared_templates']]))
        ->toBe(['schema_objects', 'shared_templates']);
});

it('shows the entries icon in the blueprint editor', function (): void {
    $field = new Field('inherit_from', ['type' => 'schema_template_entries']);

    expect(mustBe(Fieldtype::class, $field->fieldtype(), 'the fieldtype')->icon())->toBe('fieldtype-entries');
});

it('counts among the entries fields a schema snippet can load', function (): void {
    templatePickerFilters('schema_objects')->assertOk();

    $entry = mustBe(StatamicEntry::class, Entry::make(), 'the entry');
    $entry->collection('schema_objects');

    $collect = new SchemaOutputMethod(SchemaOutputService::class, 'collectEntriesFieldHandles');

    expect($collect->invoke(app(SchemaOutputService::class), $entry))->toContain('inherit_from');
});

it('is not offered in the blueprint editor', function (): void {
    $field = new Field('inherit_from', ['type' => 'schema_template_entries']);

    expect(mustBe(Fieldtype::class, $field->fieldtype(), 'the fieldtype')->selectable())->toBeFalse();
});

it('adds the configured collection to the whole configuration only, and leaves another key that holds an array alone', function (): void {
    config(['aether-schema.schema_objects_collection' => 'templates']);

    $field = new Field('inherit_from', ['type' => 'schema_template_entries', 'extras' => ['a' => 1]]);
    $fieldtype = mustBe(Fieldtype::class, $field->fieldtype(), 'the fieldtype');

    expect($fieldtype->config('extras'))->toBe(['a' => 1])
        ->and($fieldtype->config())->toHaveKey('collections', ['templates']);
});
