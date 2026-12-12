<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PHPUnit\Framework\Assert;
use Statamic\Fields\Field;
use UAMSWeb\Aether\Enums\SchemaEnumerationMember;
use UAMSWeb\Aether\Enums\SchemaType as SchemaTypeEnum;
use UAMSWeb\Aether\Schema\Fieldtypes\SchemaType;
use UAMSWeb\Aether\Schema\Rules\ChainedSchemaTypeComplete;
use UAMSWeb\Aether\Schema\Templates\SchemaTypeOptions;

/**
 * Unit tests for SchemaType fieldtype (chained vs single normalization).
 */
it('ignores the single-mode default config for chained default value', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
        'default' => 'Organization',
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->defaultValue();

    expect($out)->toBeArray();
    expect(data_get($out, 'selections'))->toBe([]);
    expect(collect(is_array($out) ? $out : []))->not->toHaveKey('value');
});

it('prefills the sole configured starting type when chained and required', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Audience'],
        'validate' => ['required'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->defaultValue();

    expect(data_get($out, 'selections'))->toBe(['Audience']);
    expect(data_get($out, 'value'))->toBe('Audience');
});

it('keeps an empty chain when multiple starting types are configured', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing', 'Person'],
        'validate' => ['required'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->defaultValue();

    expect(data_get($out, 'selections'))->toBe([]);
    expect(collect(is_array($out) ? $out : []))->not->toHaveKey('value');
});

it('keeps a valid chain and derives value from the last selection', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->process([
        'selections' => ['Thing', 'Organization', 'EducationalOrganization', 'CollegeOrUniversity'],
        'value' => 'Wrong',
    ]);

    expect(data_get($out, 'selections'))->toBe(
        ['Thing', 'Organization', 'EducationalOrganization', 'CollegeOrUniversity']
    );
    expect(data_get($out, 'value'))->toBe('CollegeOrUniversity');
});

it('truncates the chain when a step is not an immediate subtype of the parent', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->process([
        'selections' => ['Thing', 'Organization', 'Article'],
    ]);

    expect(data_get($out, 'selections'))->toBe(['Thing', 'Organization']);
    expect(data_get($out, 'value'))->toBe('Organization');
});

it('persists chain_complete when provided in chained process', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->process([
        'selections' => ['Thing', 'Organization', 'EducationalOrganization'],
        'chain_complete' => true,
    ]);

    expect(data_get($out, 'chain_complete'))->toBeTrue();
    expect(data_get($out, 'value'))->toBe('EducationalOrganization');
});

it('returns null from chained process when nothing is selected', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->process(null))->toBeNull();
    expect($fieldtype->process([]))->toBeNull();
    expect($fieldtype->process(['selections' => []]))->toBeNull();
    expect($fieldtype->process(['selections' => [], 'value' => null]))->toBeNull();
});

it('augments chained null to the default shape with no value key', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->augment(null);

    expect($out)->toBeArray();
    expect(data_get($out, 'selections'))->toBe([]);
    expect(collect(is_array($out) ? $out : []))->not->toHaveKey('value');
});

it('filters single multiple mode to allowed subtree types only', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'starting_types' => ['Organization'],
        'multiple' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->process(['EducationalOrganization', 'Thing', 'Airline']);

    expect(collect(is_array($out) ? $out : []))->toContain('EducationalOrganization');
    expect(collect(is_array($out) ? $out : []))->toContain('Airline');
    expect(collect(is_array($out) ? $out : []))->not->toContain('Thing');
});

it('returns one allowed type or null in single scalar mode', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'starting_types' => ['Organization'],
        'multiple' => false,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->process('Airline'))->toBe('Airline');
    expect($fieldtype->process('Thing'))->toBeNull();
});

it('returns chained extra rules keys when the field is required', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
        'required' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->extraRules();

    expect($rules)->toHaveKey('path.selections');
    expect($rules)->toHaveKey('path.value');
    expect($rules)->not->toHaveKey('path');

    $fieldRules = $fieldtype->fieldRules();
    expect($fieldRules)->toBeArray();
    /** @var array<int, mixed> $fieldRules */
    expect($fieldRules[\count($fieldRules) - 1])->toBeInstanceOf(ChainedSchemaTypeComplete::class);
});

it('ignores a stale multiple flag for chained required rules', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'multiple' => true,
        'starting_types' => ['Thing'],
        'required' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->extraRules();

    expect($rules)->toHaveKey('path.selections');
    expect($rules)->toHaveKey('path.value');
    expect($rules)->not->toHaveKey('path');
    expect($rules)->not->toHaveKey('path.*');

    $fieldRules = $fieldtype->fieldRules();
    expect($fieldRules)->toBeArray();
    /** @var array<int, mixed> $fieldRules */
    expect($fieldRules[\count($fieldRules) - 1])->toBeInstanceOf(ChainedSchemaTypeComplete::class);
});

it('returns root handle rules for single multiple mode when required', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'starting_types' => ['Organization'],
        'multiple' => true,
        'required' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->extraRules();

    expect($rules)->toHaveKey('path');
    expect($rules)->toHaveKey('path.*');
});

it('accepts a terminal enumeration member after its parent type', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalSpecialty'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $out = $fieldtype->process([
        'selections' => ['MedicalSpecialty', 'Anesthesia'],
    ]);

    expect(data_get($out, 'selections'))->toBe(['MedicalSpecialty', 'Anesthesia']);
    expect(data_get($out, 'value'))->toBe('Anesthesia');
});

it('exposes merged subtype and enumeration rows with disambiguating labels', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['SizeSystemEnumeration'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $preload = $fieldtype->preload();
    $rows = data_get($preload, 'chained_next_options_by_parent.SizeSystemEnumeration', []);

    $byValue = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $value = data_get($row, 'value');
        $byValue[is_string($value) ? $value : ''] = data_get($row, 'label');
    }

    expect($byValue['WearableSizeSystemEnumeration'])->toBe('WearableSizeSystemEnumeration (subtype)');
    expect($byValue['SizeSystemImperial'])->toBe('SizeSystemImperial (enumeration member)');
    expect($byValue['SizeSystemMetric'])->toBe('SizeSystemMetric (enumeration member)');

    expect(data_get($preload, 'type_descriptions'))->toBeArray();
    expect(collect(is_array(data_get($preload, 'type_descriptions')) ? data_get($preload, 'type_descriptions') : []))
        ->toHaveKey('SizeSystemEnumeration');
    $description = data_get($preload, 'type_descriptions.SizeSystemEnumeration');
    expect(trim(is_string($description) ? $description : ''))->not->toBe('');
});

it('lists enumeration member names for medical specialty including anesthesia', function (): void {
    $names = SchemaEnumerationMember::memberNamesForEnumerationType('MedicalSpecialty');

    expect($names)->toContain('Anesthesia');
});

it('orders sometimes before required in field rules', function (): void {
    $field = new Field('schema_type', [
        'type' => 'schema_type',
        'mode' => 'single',
        'validate' => ['required', 'sometimes', 'min:99'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->fieldRules();

    expect($rules)->toBe(['sometimes', 'required', 'min:99']);
});

it('orders sometimes for pipe-separated string validate', function (): void {
    $field = new Field('schema_type', [
        'type' => 'schema_type',
        'mode' => 'single',
        'validate' => 'required|sometimes',
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->fieldRules();

    expect($rules)->toBe(['sometimes', 'required']);
});

it('prepends sometimes to dotted keys when validate includes sometimes', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
        'validate' => ['required', 'sometimes'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $rules = $fieldtype->extraRules();

    // extraRules() keys contain literal dots; pass data_get() an array of segments
    // so the dotted key is taken literally rather than traversed as nested.
    expect(data_get($rules, ['path.selections', 0]))->toBe('sometimes');
    expect(collect(is_array(data_get($rules, ['path.selections'])) ? data_get($rules, ['path.selections']) : []))
        ->toContain('required');
    expect(data_get($rules, ['path.value', 0]))->toBe('sometimes');
    expect(collect(is_array(data_get($rules, ['path.value'])) ? data_get($rules, ['path.value']) : []))
        ->toContain('required');
    expect($rules)->not->toHaveKey('path');

    $fieldRules = $fieldtype->fieldRules();
    expect($fieldRules)->toBeArray();
    /** @var array<int, mixed> $fieldRules */
    expect($fieldRules[0])->toBe('sometimes');
    expect(collect($fieldRules))->toContain('required');
    expect($fieldRules[\count($fieldRules) - 1])->toBeInstanceOf(ChainedSchemaTypeComplete::class);
});

it('keeps the Statamic field required for a chained validate-only required field', function (): void {
    $field = new Field('schema_type', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Audience'],
        'validate' => ['required'],
    ]);
    $field->setValue([]);

    expect($field->isRequired())->toBeTrue();
    expect(data_get($field->toPublishArray(), 'required'))->toBeTrue();
});

it('resolves chained drill-down false when thing only without the stop sentinel', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->chainedDrilldownResolvedForRequired([
        'selections' => ['Thing'],
        'value' => 'Thing',
    ]))->toBeFalse();
});

it('resolves chained drill-down true when stop sentinel is set at a non-leaf', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Thing'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->chainedDrilldownResolvedForRequired([
        'selections' => ['Thing'],
        'value' => 'Thing',
        'chain_complete' => true,
    ]))->toBeTrue();
});

it('resolves chained drill-down true for an enumeration terminal selection', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalSpecialty'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->chainedDrilldownResolvedForRequired([
        'selections' => ['MedicalSpecialty', 'Anesthesia'],
        'value' => 'Anesthesia',
    ]))->toBeTrue();
});

it('removes excluded types and their descendants from the single-mode picker', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician', 'VeterinaryCare'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $values = data_get($fieldtype->preload(), 'single_select_values');

    expect($values)->toContain('Hospital', 'MedicalClinic', 'Pharmacy', 'Dentist', 'DiagnosticLab');
    expect($values)->not->toContain('Physician');
    expect($values)->not->toContain('VeterinaryCare');
});

it('leaves excluded types and their descendants out of the drill-down subtree', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Dentist', 'Physician', 'VeterinaryCare'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $preload = $fieldtype->preload();

    /** @var array<string, string> $subtree */
    $subtree = data_get($preload, 'subtree_type_names', []);

    /** @var array<string, list<string>> $children */
    $children = data_get($preload, 'children_by_type', []);

    // Dentist sits in the middle of its parent's children, so dropping it leaves a gap in the keys
    $excluded = [
        'Dentist',
        ...SchemaTypeEnum::descendantsOf('Dentist'),
        'Physician',
        ...SchemaTypeEnum::descendantsOf('Physician'),
        'VeterinaryCare',
        ...SchemaTypeEnum::descendantsOf('VeterinaryCare'),
    ];

    expect(SchemaTypeEnum::descendantsOf('Physician'))->not->toBeEmpty()
        ->and($subtree)->toContain('MedicalOrganization', 'Hospital')
        ->and($children['MedicalOrganization'])->toBeList()
        ->and(array_keys($children))->toContain('MedicalOrganization', 'Hospital')
        ->and(array_intersect($excluded, $subtree))->toBe([])
        ->and(array_intersect($excluded, array_keys($children)))->toBe([])
        ->and(array_intersect($excluded, array_merge(...array_values($children))))->toBe([]);
});

it('normalizes excluded values out of single-mode storage', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician', 'VeterinaryCare'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect($fieldtype->process(['Hospital', 'Physician']))->toBe(['Hospital']);
});

it('removes excluded types from the chained drill-down and truncates a chain through them', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalOrganization'],
        'excluded_types' => ['Physician'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    /** @var list<array<string, mixed>> $childOptions */
    $childOptions = data_get($fieldtype->preload(), 'chained_next_options_by_parent.MedicalOrganization', []);
    $childValues = array_column($childOptions, 'value');
    expect($childValues)->toContain('Hospital');
    expect($childValues)->not->toContain('Physician');

    $out = $fieldtype->process(['selections' => ['MedicalOrganization', 'Physician']]);
    expect(data_get($out, 'selections'))->toBe(['MedicalOrganization']);
});

it('removes an excluded enumeration member from the picker', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['MedicalImagingTechnique'],
        'excluded_types' => ['CT'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    $values = data_get($fieldtype->preload(), 'single_select_values');
    expect($values)->toContain('MRI');
    expect($values)->not->toContain('CT');
});

it('removes an excluded enumeration member from the chained drill-down', function (): void {
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['MedicalImagingTechnique'],
        'excluded_types' => ['CT'],
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    /** @var list<array<string, mixed>> $rowOptions */
    $rowOptions = data_get($fieldtype->preload(), 'chained_next_options_by_parent.MedicalImagingTechnique', []);
    $rowValues = array_column($rowOptions, 'value');
    expect($rowValues)->toContain('MRI');
    expect($rowValues)->not->toContain('CT');
});

/**
 * Explicit "None applies" selectable option.
 *
 * The sentinel is recorded in storage (distinct from empty, so it satisfies
 * `required`) and shown in the CP, but omitted from augmented/JSON-LD output.
 *
 * @param  array<string, mixed>  $overrides
 */
function noneField(array $overrides = []): SchemaType
{
    $field = new Field('path', array_merge([
        'type' => 'schema_type',
        'mode' => 'single',
        'multiple' => true,
        'starting_types' => ['Organization'],
        'none_option' => true,
    ], $overrides));
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    return $fieldtype;
}

it('keeps the None sentinel in single-multiple storage when enabled', function (): void {
    expect(noneField()->process([SchemaType::NONE_VALUE]))->toBe([SchemaType::NONE_VALUE]);
});

it('rejects the None sentinel from storage when the option is disabled', function (): void {
    expect(noneField(['none_option' => false])->process([SchemaType::NONE_VALUE]))->toBe([]);
});

it('collapses to the None sentinel when mixed with real selections in storage', function (): void {
    // Server-side backstop: the sentinel always wins so storage never mixes
    // None with real members (the Vue enforces the same exclusivity in the UI).
    expect(noneField()->process(['Airline', SchemaType::NONE_VALUE]))->toBe([SchemaType::NONE_VALUE]);
});

it('keeps the None sentinel in single-scalar storage when enabled', function (): void {
    expect(noneField(['multiple' => false])->process(SchemaType::NONE_VALUE))->toBe(SchemaType::NONE_VALUE);
});

it('omits the None sentinel from augmented single-multiple output', function (): void {
    expect(noneField()->augment([SchemaType::NONE_VALUE]))->toBe([]);
    expect(noneField()->augment(['Airline']))->toBe(['Airline']);
});

it('omits the None sentinel from augmented single-scalar output', function (): void {
    expect(noneField(['multiple' => false])->augment(SchemaType::NONE_VALUE))->toBeNull();
});

it('lets the None sentinel satisfy a required single-multiple field', function (): void {
    $rules = noneField(['required' => true])->extraRules();

    expect(Validator::make(['path' => [SchemaType::NONE_VALUE]], $rules)->passes())->toBeTrue();
    expect(Validator::make(['path' => []], $rules)->passes())->toBeFalse();
});

it('rejects the None sentinel under validation when the option is disabled', function (): void {
    $rules = noneField(['required' => true, 'none_option' => false])->extraRules();

    expect(Validator::make(['path' => [SchemaType::NONE_VALUE]], $rules)->passes())->toBeFalse();
});

it('exposes the None option in preload meta when enabled', function (): void {
    $preload = noneField(['none_option_label' => 'No relevant specialty'])->preload();

    expect(data_get($preload, 'none_option'))->toBeTrue();
    expect(data_get($preload, 'none_option_label'))->toBe('No relevant specialty');
    expect(data_get($preload, 'none_value'))->toBe(SchemaType::NONE_VALUE);
});

it('reports the None option disabled in preload meta when off', function (): void {
    expect(data_get(noneField(['none_option' => false])->preload(), 'none_option'))->toBeFalse();
});

it('preserves real selections when augmenting an array that mixes None with real types', function (): void {
    // The sentinel is omitted on output; real members survive (storage enforces
    // exclusivity, so this mixed shape only arises from hand-edited YAML).
    expect(noneField()->augment([SchemaType::NONE_VALUE, 'Airline']))->toBe(['Airline']);
    expect(noneField()->augment(['Airline', SchemaType::NONE_VALUE, 'EducationalOrganization']))
        ->toBe(['Airline', 'EducationalOrganization']);
});

it('treats none_option as off in chained mode even if a blueprint sets it', function (): void {
    // None applies is single-mode-only; a hand-edited chained blueprint must not
    // leak the sentinel into the chained terminal-value allow-set.
    $field = new Field('path', [
        'type' => 'schema_type',
        'mode' => 'chained',
        'starting_types' => ['Organization'],
        'none_option' => true,
        'required' => true,
    ]);
    $fieldtype = new SchemaType;
    $fieldtype->setField($field);

    expect(data_get($fieldtype->preload(), 'none_option'))->toBeFalse();

    $rules = $fieldtype->extraRules();
    $passes = Validator::make(
        ['path' => ['selections' => [SchemaType::NONE_VALUE], 'value' => SchemaType::NONE_VALUE]],
        $rules
    )->passes();
    expect($passes)->toBeFalse();
});

it('rejects the None sentinel from single-scalar storage when disabled', function (): void {
    expect(noneField(['multiple' => false, 'none_option' => false])->process(SchemaType::NONE_VALUE))
        ->toBeNull();
});

it('lets the None sentinel satisfy a required single-scalar field, and rejects it when disabled', function (): void {
    $enabled = noneField(['multiple' => false, 'required' => true])->extraRules();
    expect(Validator::make(['path' => SchemaType::NONE_VALUE], $enabled)->passes())->toBeTrue();

    $disabled = noneField(['multiple' => false, 'none_option' => false, 'required' => true])->extraRules();
    expect(Validator::make(['path' => SchemaType::NONE_VALUE], $disabled)->passes())->toBeFalse();
});

/**
 * The fieldtype's own contract, pinned so every mutant of the class is decided by a
 * test or carries a reason.
 *
 * @param  array<array-key, mixed>  $config  Field config, merged over `type: schema_type`
 */
function schemaTypeFieldtype(array $config = []): SchemaType
{
    $fieldtype = new SchemaType;
    $fieldtype->setField(new Field('path', array_merge(['type' => 'schema_type'], $config)));

    return $fieldtype;
}

/**
 * One list from the fieldtype's preload.
 *
 * @return array<array-key, mixed>
 */
function schemaTypePreloaded(SchemaType $fieldtype, string $key): array
{
    $value = $fieldtype->preload()[$key] ?? null;
    Assert::assertIsArray($value);

    return $value;
}

/**
 * The class name of each rule, or the rule itself when it is a string.
 *
 * @param  array<int, mixed>|string|null  $rules
 * @return list<mixed>
 */
function schemaTypeRuleNames(array|string|null $rules): array
{
    return array_values(array_map(static fn (mixed $rule): mixed => is_object($rule) ? $rule::class : $rule, (array) $rules));
}

it('describes itself in the fieldtype picker', function (): void {
    $fieldtype = new SchemaType;

    expect($fieldtype->keywords())->toBe(['Schema.org', 'schema.org', 'Schema', 'type', 'Thing', 'subtype', 'hierarchy'])
        ->and($fieldtype->categories())->toBe(['special', 'structured'])
        ->and($fieldtype->selectable())->toBeTrue()
        ->and($fieldtype->localizable())->toBeFalse()
        ->and($fieldtype->component())->toBe('schema_type')
        ->and($fieldtype->icon())->toBe('array');
});

it('builds its blueprint config with every option and default', function (): void {
    $typeOptions = SchemaTypeOptions::schemaObjectTypes();
    $excludedOptions = $typeOptions;
    foreach (SchemaEnumerationMember::cases() as $member) {
        $excludedOptions[$member->value] = $member->value.' (enumeration member)';
    }

    $items = (fn (): array => $this->configFieldItems())->call(new SchemaType);

    expect($items)->toBe([
        [
            'display' => __('aether-schema::fieldtypes.schema_type.config.section_heading'),
            'fields' => [
                'mode' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.mode_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.mode_instructions'),
                    'type' => 'radio',
                    'options' => [
                        'chained' => __('aether-schema::fieldtypes.schema_type.config.mode_chained'),
                        'single' => __('aether-schema::fieldtypes.schema_type.config.mode_single'),
                    ],
                    'default' => 'chained',
                    'validate' => ['required'],
                ],
                'starting_types' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.starting_types_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.starting_types_instructions'),
                    'type' => 'select',
                    'options' => $typeOptions,
                    'multiple' => true,
                    'clearable' => false,
                    'default' => ['Thing'],
                    'validate' => ['required', 'array', 'min:1'],
                ],
                'excluded_types' => [
                    'display' => 'Excluded Types',
                    'instructions' => 'Optionally remove specific types (and their descendants) or enumeration members from the offered options: e.g. keep the semantic root `MedicalOrganization` while omitting `Physician` and `VeterinaryCare`.',
                    'type' => 'select',
                    'options' => $excludedOptions,
                    'multiple' => true,
                    'clearable' => true,
                    'default' => [],
                ],
                'clearable' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.clearable_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.clearable_instructions'),
                    'type' => 'toggle',
                    'default' => true,
                ],
                'searchable' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.searchable_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.searchable_instructions'),
                    'type' => 'toggle',
                    'default' => true,
                ],
                'multiple' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.multiple_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.multiple_instructions'),
                    'type' => 'toggle',
                    'default' => true,
                    'if' => ['mode' => 'single'],
                ],
                'default' => [
                    'display' => __('aether-schema::fieldtypes.schema_type.config.default_display'),
                    'instructions' => __('aether-schema::fieldtypes.schema_type.config.default_instructions'),
                    'type' => 'text',
                    'default' => null,
                    'if' => ['mode' => 'single'],
                ],
                'none_option' => [
                    'display' => 'Add a "None applies" option',
                    'instructions' => 'Adds a labeled, requirement-satisfying "None applies" choice that records an explicit sentinel (distinct from an empty/cleared value) and is omitted from JSON-LD output. In multi-select it is mutually exclusive with real selections.',
                    'type' => 'toggle',
                    'default' => false,
                    'if' => ['mode' => 'single'],
                ],
                'none_option_label' => [
                    'display' => 'Label for the "None applies" option',
                    'type' => 'text',
                    'default' => 'None: no available option is relevant',
                    'if' => ['none_option' => true],
                ],
            ],
        ],
    ])->and($excludedOptions)->toHaveKey('Female', 'Female (enumeration member)');
});

it('preloads the subtree, its children, the next-step rows, the values and their descriptions', function (): void {
    $wearable = SchemaEnumerationMember::memberNamesForEnumerationType('WearableSizeSystemEnumeration');
    $values = ['SizeSystemEnumeration', 'SizeSystemImperial', 'SizeSystemMetric', ...$wearable, 'WearableSizeSystemEnumeration'];
    sort($values);
    $descriptions = [];
    foreach ($values as $name) {
        $descriptions[$name] = SchemaTypeEnum::typeDescriptionFor($name) ?? SchemaEnumerationMember::from($name)->description();
    }

    expect(schemaTypeFieldtype(['starting_types' => ['SizeSystemEnumeration']])->preload())->toBe([
        'subtree_type_names' => ['SizeSystemEnumeration', 'WearableSizeSystemEnumeration'],
        'children_by_type' => [
            'SizeSystemEnumeration' => ['WearableSizeSystemEnumeration'],
            'WearableSizeSystemEnumeration' => [],
        ],
        'chained_next_options_by_parent' => [
            'SizeSystemEnumeration' => [
                ['value' => 'SizeSystemImperial', 'label' => 'SizeSystemImperial (enumeration member)'],
                ['value' => 'SizeSystemMetric', 'label' => 'SizeSystemMetric (enumeration member)'],
                ['value' => 'WearableSizeSystemEnumeration', 'label' => 'WearableSizeSystemEnumeration (subtype)'],
            ],
            'WearableSizeSystemEnumeration' => array_map(static fn (string $m): array => ['value' => $m, 'label' => $m], $wearable),
        ],
        'single_select_values' => $values,
        'type_descriptions' => $descriptions,
        'none_option' => false,
        'none_option_label' => 'None: no available option is relevant',
        'none_value' => SchemaType::NONE_VALUE,
    ])->and($descriptions)->toHaveKey('SizeSystemImperial');
});

it('sorts the subtree and the values when the starting type does not sort first', function (): void {
    $fieldtype = schemaTypeFieldtype(['starting_types' => ['MedicalOrganization']]);
    $subtree = ['CovidTestingFacility', 'Dentist', 'DiagnosticLab', 'Hospital', 'IndividualPhysician', 'MedicalClinic', 'MedicalOrganization', 'Pharmacy', 'Physician', 'PhysiciansOffice', 'VeterinaryCare'];
    $rows = schemaTypePreloaded($fieldtype, 'chained_next_options_by_parent')['MedicalOrganization'] ?? null;
    Assert::assertIsArray($rows);

    expect(schemaTypePreloaded($fieldtype, 'subtree_type_names'))->toBe($subtree)
        ->and(schemaTypePreloaded($fieldtype, 'single_select_values'))->toBe($subtree)
        ->and(array_column($rows, 'label'))
        ->toBe(['Dentist', 'DiagnosticLab', 'Hospital', 'MedicalClinic', 'Pharmacy', 'Physician', 'VeterinaryCare']);
});

it('uses the single-mode default config for a new single-mode entry', function (bool $multiple, mixed $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'single', 'multiple' => $multiple, 'starting_types' => ['MedicalOrganization'], 'default' => 'Dentist'])->defaultValue())
        ->toBe($expected);
})->with([
    'one value' => [false, 'Dentist'],
    'several values' => [true, ['Dentist']],
]);

it('starts a chained entry empty when the fieldtype has no field', function (): void {
    expect((new SchemaType)->defaultValue())->toBe(['selections' => []]);
});

it('normalizes single-mode input before the form binds it and before validation', function (): void {
    $fieldtype = schemaTypeFieldtype(['mode' => 'single', 'multiple' => false, 'starting_types' => ['MedicalOrganization']]);

    expect($fieldtype->preProcess('Dentist'))->toBe('Dentist')
        ->and($fieldtype->preProcess('Person'))->toBeNull()
        ->and($fieldtype->preProcessValidatable(['Hospital']))->toBe('Hospital');
});

it('keeps the None sentinel in an augmented one-value list only when the option is on', function (bool $noneOption, ?string $expected): void {
    $fieldtype = schemaTypeFieldtype([
        'mode' => 'single',
        'multiple' => false,
        'starting_types' => ['MedicalOrganization'],
        'none_option' => $noneOption,
    ]);

    expect($fieldtype->augment([SchemaType::NONE_VALUE, 'Dentist']))->toBe($expected);
})->with([
    'on: the sentinel is dropped and the real value read' => [true, 'Dentist'],
    'off: the first item is read as stored' => [false, null],
]);

it('gives the root rules for each mode', function (array $config, array $expected): void {
    expect(schemaTypeFieldtype($config)->rules())->toBe($expected);
})->with([
    'chained' => [['mode' => 'chained'], ['array']],
    'single, one value' => [['mode' => 'single', 'multiple' => false], ['nullable', 'string']],
    'single, several values' => [['mode' => 'single', 'multiple' => true], ['nullable', 'array']],
]);

it('returns the blueprint rules unchanged when the fieldtype has no field', function (): void {
    expect((new SchemaType)->fieldRules())->toBeNull();
});

it('appends the drill-down rule to a required chained field whatever its validate holds', function (mixed $validate, array $expected): void {
    $config = ['mode' => 'chained', 'required' => true];
    if ($validate !== 'absent') {
        $config['validate'] = $validate;
    }

    expect(schemaTypeRuleNames(schemaTypeFieldtype($config)->fieldRules()))->toBe($expected);
})->with([
    'no validate' => ['absent', [ChainedSchemaTypeComplete::class]],
    'null' => [null, [ChainedSchemaTypeComplete::class]],
    'empty string' => ['', [ChainedSchemaTypeComplete::class]],
    'a rule string' => ['required|min:1', ['required', 'min:1', ChainedSchemaTypeComplete::class]],
]);

it('reads an empty chain as resolved for the required check', function (mixed $value): void {
    expect(schemaTypeFieldtype(['mode' => 'chained'])->chainedDrilldownResolvedForRequired($value))->toBeTrue();
})->with([
    'null' => [null],
    'no selections' => [['selections' => []]],
    'only invalid selections' => [['selections' => ['Person']]],
]);

it('adds no extra rules without a field or when the field is optional', function (): void {
    expect((new SchemaType)->extraRules())->toBe([])
        ->and(schemaTypeFieldtype(['mode' => 'chained'])->extraRules())->toBe([])
        ->and(schemaTypeFieldtype(['mode' => 'single', 'validate' => ['nullable']])->extraRules())->toBe([]);
});

it('gives each mode its required rules over the allowed names', function (array $config, Closure $expected): void {
    $allowed = schemaTypePreloaded(schemaTypeFieldtype($config), 'single_select_values');

    expect(schemaTypeFieldtype([...$config, 'validate' => ['required']])->extraRules())->toEqual($expected($allowed));
})->with([
    'single, one value' => [
        ['mode' => 'single', 'multiple' => false, 'starting_types' => ['MedicalOrganization']],
        fn (array $allowed): array => ['path' => ['required', 'string', Rule::in($allowed)]],
    ],
    'single, several values' => [
        ['mode' => 'single', 'multiple' => true, 'starting_types' => ['MedicalOrganization']],
        fn (array $allowed): array => ['path' => ['required', 'array', 'min:1'], 'path.*' => ['string', Rule::in($allowed)]],
    ],
    'chained' => [
        ['mode' => 'chained', 'starting_types' => ['MedicalOrganization']],
        fn (array $allowed): array => ['path.selections' => ['required', 'array', 'min:1'], 'path.value' => ['required', 'string', Rule::in($allowed)]],
    ],
]);

it('reads the multiple flag as true when it is null and by its truthiness otherwise', function (mixed $multiple, mixed $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'single', 'multiple' => $multiple, 'starting_types' => ['MedicalOrganization']])->process('Dentist'))
        ->toBe($expected);
})->with([
    'null' => [null, ['Dentist']],
    'one' => [1, ['Dentist']],
    'zero' => [0, 'Dentist'],
]);

it('falls back to Thing when no configured starting type is usable', function (mixed $startingTypes): void {
    expect(schemaTypeFieldtype(['mode' => 'chained', 'validate' => ['required'], 'starting_types' => $startingTypes])->defaultValue())
        ->toBe(['selections' => ['Thing'], 'value' => 'Thing']);
})->with([
    'a string, not a list' => ['Audience'],
    'an empty list' => [[]],
    'no Schema type' => [['NotAType', '', 5]],
]);

it('keeps each valid starting type once, in order', function (array $startingTypes): void {
    expect(schemaTypeFieldtype(['mode' => 'chained', 'validate' => ['required'], 'starting_types' => $startingTypes])->defaultValue())
        ->toBe(['selections' => ['Audience'], 'value' => 'Audience']);
})->with([
    'invalid entries before it' => [['', 5, 'NotAType', 'Audience']],
    'a repeat' => [['Audience', 'Audience']],
]);

it('reads excluded types from a list only, skipping entries that are not strings', function (mixed $excluded, bool $physicianOffered): void {
    $values = schemaTypePreloaded(schemaTypeFieldtype(['mode' => 'single', 'starting_types' => ['MedicalOrganization'], 'excluded_types' => $excluded]), 'single_select_values');

    expect(in_array('Physician', $values, true))->toBe($physicianOffered)
        ->and(in_array('IndividualPhysician', $values, true))->toBe($physicianOffered)
        ->and(in_array('Hospital', $values, true))->toBeTrue();
})->with([
    'a string, not a list' => ['Physician', true],
    'after entries that are not names' => [[5, '', 'Physician'], false],
]);

it('labels the None option from config, falling back for an empty or non-string label', function (mixed $label, string $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'single', 'none_option' => true, 'none_option_label' => $label])->preload()['none_option_label'])
        ->toBe($expected);
})->with([
    'a label' => ['Not applicable', 'Not applicable'],
    'empty' => ['', 'None: no available option is relevant'],
    'not a string' => [5, 'None: no available option is relevant'],
]);

it('normalizes chained selections, skipping non-names and stopping at the first invalid step', function (array $selections, ?array $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'chained', 'starting_types' => ['Thing']])->process(['selections' => $selections]))
        ->toBe($expected);
})->with([
    'items that are not names first' => [[5, '', 'NotAType', 'Thing', 'Organization'], ['selections' => ['Thing', 'Organization'], 'value' => 'Organization']],
    'a first step that is not a starting type' => [['Person', 'Thing'], null],
    'an invalid step mid-chain' => [['Thing', 'Organization', 'Person', 'Physician'], ['selections' => ['Thing', 'Organization'], 'value' => 'Organization']],
]);

it('stores a chain with only the stop flag, and nothing for an empty chain', function (): void {
    $fieldtype = schemaTypeFieldtype(['mode' => 'chained']);

    expect($fieldtype->process(['selections' => [], 'chain_complete' => true]))->toBe(['selections' => [], 'chain_complete' => true])
        ->and($fieldtype->process(['selections' => []]))->toBeNull()
        ->and($fieldtype->process('Thing'))->toBeNull();
});

it('normalizes a several-value single field to allowed names, once each, as a list', function (mixed $data, array $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'single', 'multiple' => true, 'starting_types' => ['MedicalOrganization']])->process($data))
        ->toBe($expected);
})->with([
    'an allowed name alone' => ['Dentist', ['Dentist']],
    'a name not allowed' => ['Person', []],
    'neither a name nor a list' => [5, []],
    'a mixed list with repeats' => [[5, [], '', 'Dentist', 'Dentist', 'Person', 'Hospital', 'Dentist'], ['Dentist', 'Hospital']],
]);

it('normalizes a one-value single field to its first allowed name', function (mixed $data, ?string $expected): void {
    expect(schemaTypeFieldtype(['mode' => 'single', 'multiple' => false, 'starting_types' => ['MedicalOrganization']])->process($data))
        ->toBe($expected);
})->with([
    'a list, first allowed' => [['Dentist', 'Hospital'], 'Dentist'],
    'a list, first not allowed' => [['Person', 'Dentist'], null],
    'an empty list' => [[], null],
    'a list starting with an empty name' => [['', 'Dentist'], null],
    'a list starting with a number' => [[5, 'Dentist'], null],
    'a list starting with a list' => [[['Dentist']], null],
    'an allowed name' => ['Hospital', 'Hospital'],
    'an empty name' => ['', null],
    'a number' => [5, null],
    'an object' => [new stdClass, null],
]);
