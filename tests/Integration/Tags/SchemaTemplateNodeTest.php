<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder as EloquentQueryBuilder;
use Illuminate\Database\Query\Builder as DatabaseQueryBuilder;
use Illuminate\Support\Collection;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Query\Builder as StatamicQueryBuilder;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Fields\Value;
use Statamic\Tags\Context;
use Statamic\Tags\Parameters;
use UAMSWeb\Aether\Schema\Tags\SchemaTemplateNode;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContext;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateInstanceWatermarkBag;

uses(MockeryPHPUnitIntegration::class);

/**
 * Unit tests for the SchemaTemplateNode tag: id collection, and everything `index()` hands
 * to SchemaOutputService.
 */

/**
 * Example schema_objects entry id (fixture shape).
 *
 * @var string
 */
const SCHEMA_TEMPLATE_NODE_UUID_A = '58185f50-22a4-48e7-9575-b86a1fdffef9';

/**
 * Second example id for multi-id cases.
 *
 * @var string
 */
const SCHEMA_TEMPLATE_NODE_UUID_B = '68185f50-22a4-48e7-9575-b86a1fdffef0';

/**
 * Invoke private collectTemplateEntryIds with mocked tag parameters.
 *
 * @param  array<string, mixed>  $params  Parameter map for the tag
 * @return array<int, string>
 */
function schemaTemplateNodeCollectTemplateEntryIds(array $params): array
{
    // Build a mock Parameters object that resolves keys from the map
    $parameters = Mockery::mock(Parameters::class);

    // Return stored values for get() like Antlers would supply
    $parameters->shouldReceive('get')
        ->andReturnUsing(
            fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default
        );

    // Instantiate the tag and inject parameters via reflection
    $tag = new SchemaTemplateNode;
    $reflection = new ReflectionClass($tag);
    $paramsProperty = $reflection->getProperty('params');
    $paramsProperty->setValue($tag, $parameters);

    // Call the private collector
    $method = $reflection->getMethod('collectTemplateEntryIds');

    /** @var array<int, string> $ids */
    $ids = $method->invoke($tag);

    return $ids;
}

it('unwraps value for id', function (): void {
    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => new Value(SCHEMA_TEMPLATE_NODE_UUID_A),
    ]);

    expect($result)->toBe([SCHEMA_TEMPLATE_NODE_UUID_A]);
});

it('unwraps value for pipe string and dedupes', function (): void {
    $pipe = SCHEMA_TEMPLATE_NODE_UUID_B.'|'.SCHEMA_TEMPLATE_NODE_UUID_A.'|'.SCHEMA_TEMPLATE_NODE_UUID_B;

    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => new Value($pipe),
    ]);

    expect($result)->toBe([
        SCHEMA_TEMPLATE_NODE_UUID_B,
        SCHEMA_TEMPLATE_NODE_UUID_A,
    ]);
});

it('accepts array id with nested values', function (): void {
    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => [
            new Value(SCHEMA_TEMPLATE_NODE_UUID_A),
            SCHEMA_TEMPLATE_NODE_UUID_B,
            SCHEMA_TEMPLATE_NODE_UUID_A,
        ],
    ]);

    expect($result)->toBe([
        SCHEMA_TEMPLATE_NODE_UUID_A,
        SCHEMA_TEMPLATE_NODE_UUID_B,
    ]);
});

it('accepts collection of uuid strings', function (): void {
    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => new Collection([SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_B]),
    ]);

    expect($result)->toBe([
        SCHEMA_TEMPLATE_NODE_UUID_A,
        SCHEMA_TEMPLATE_NODE_UUID_B,
    ]);
});

it('accepts collection of entries', function (): void {
    $entryA = Mockery::mock(EntryModel::class);
    $entryA->shouldReceive('id')->andReturn(SCHEMA_TEMPLATE_NODE_UUID_A);

    $entryB = Mockery::mock(EntryModel::class);
    $entryB->shouldReceive('id')->andReturn(SCHEMA_TEMPLATE_NODE_UUID_B);

    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => new Collection([$entryA, $entryB]),
    ]);

    expect($result)->toBe([
        SCHEMA_TEMPLATE_NODE_UUID_A,
        SCHEMA_TEMPLATE_NODE_UUID_B,
    ]);
});

it('resolves statamic query builder', function (): void {
    $entryA = Mockery::mock(EntryModel::class);
    $entryA->shouldReceive('id')->andReturn(SCHEMA_TEMPLATE_NODE_UUID_A);

    $entryB = Mockery::mock(EntryModel::class);
    $entryB->shouldReceive('id')->andReturn(SCHEMA_TEMPLATE_NODE_UUID_B);

    $query = Mockery::mock(StatamicQueryBuilder::class);
    $query->shouldReceive('get')
        ->once()
        ->withNoArgs()
        ->andReturn(collect([$entryA, $entryB]));

    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => $query,
    ]);

    expect($result)->toBe([
        SCHEMA_TEMPLATE_NODE_UUID_A,
        SCHEMA_TEMPLATE_NODE_UUID_B,
    ]);
});

it('accepts single entry for id', function (): void {
    $entry = Mockery::mock(EntryModel::class);
    $entry->shouldReceive('id')->andReturn(SCHEMA_TEMPLATE_NODE_UUID_A);

    $result = schemaTemplateNodeCollectTemplateEntryIds([
        'id' => $entry,
    ]);

    expect($result)->toBe([SCHEMA_TEMPLATE_NODE_UUID_A]);
});

it('collects type override type names from strings, arrays, collections, and value', function (): void {
    $tag = new SchemaTemplateNode;
    $reflection = new ReflectionClass($tag);
    $method = $reflection->getMethod('collectTypeOverrideTypeNames');

    expect($method->invoke($tag, 'Patient|Person'))->toBe(['Patient', 'Person']);

    expect($method->invoke($tag, new Value('Patient|Patient')))->toBe(['Patient']);

    expect($method->invoke($tag, ['A', new Value('B')]))->toBe(['A', 'B']);

    expect($method->invoke($tag, new Collection(['X', 'Y'])))->toBe(['X', 'Y']);

    expect($method->invoke($tag, null))->toBe([]);
    expect($method->invoke($tag, ''))->toBe([]);
});

/**
 * What `index()` handed to SchemaOutputService, or null when it never called it.
 *
 * @param  array<string, mixed>  $params  Tag parameters, built without Parameters::make()
 * @param  string  $out  Receives what `index()` returned
 * @return array{ids: array<int, string>, emit: SchemaTemplateEmitContext|null, context: array<string, mixed>}|null
 */
function schemaTemplateNodeRun(array $params, ?Context $context = null, string &$out = ''): ?array
{
    $service = new class extends SchemaOutputService
    {
        /**
         * The last call's arguments, or null before any call.
         *
         * @var array{ids: array<int, string>, emit: SchemaTemplateEmitContext|null, context: array<string, mixed>}|null
         */
        public ?array $captured = null;

        public function __construct() {}

        public function buildSchemaTemplateNodeJsonForTag(
            array $templateEntryIds,
            ?SchemaTemplateEmitContext $emitContext,
            array $antlersContext = []
        ): string {
            $this->captured = ['ids' => $templateEntryIds, 'emit' => $emitContext, 'context' => $antlersContext];

            return '{"@id":"node"}';
        }
    };
    app()->instance(SchemaOutputService::class, $service);

    $tag = new SchemaTemplateNode;
    $tag->setContext([]);

    if ($context instanceof Context) {
        $tag->context = $context;
    }

    $tag->params = new Parameters($params);
    $out = $tag->index();

    return $service->captured;
}

/**
 * What `index()` handed to SchemaOutputService, failing when it never called it.
 *
 * @param  array<string, mixed>  $params  Tag parameters, built without Parameters::make()
 * @param  string  $out  Receives what `index()` returned
 * @return array{ids: array<int, string>, emit: SchemaTemplateEmitContext|null, context: array<string, mixed>}
 */
function schemaTemplateNodeCall(array $params, ?Context $context = null, string &$out = ''): array
{
    $run = schemaTemplateNodeRun($params, $context, $out);

    if ($run === null) {
        throw new RuntimeException('index() did not call the output service.');
    }

    return $run;
}

/**
 * A Context whose `all()` differs from what `get()` and `has()` read, as a nested
 * replicator loop's context can.
 *
 * @param  array<string, mixed>  $readable  What `get()` and `has()` see
 * @param  array<string, mixed>  $listed  What `all()` returns
 */
function schemaTemplateNodeContext(array $readable, array $listed): Context
{
    return new class($readable, $listed) extends Context
    {
        /**
         * @param  array<string, mixed>  $readable
         * @param  array<string, mixed>  $listed
         */
        public function __construct(array $readable, private array $listed)
        {
            parent::__construct($readable);
        }

        public function all(): array
        {
            return $this->listed;
        }
    };
}

/**
 * An emit context with empty graph state.
 */
function schemaTemplateNodeEmitContext(): SchemaTemplateEmitContext
{
    $entryIds = [];
    $nodeIds = [];
    $materialized = [];

    return new SchemaTemplateEmitContext($entryIds, $nodeIds, $materialized, [], null, new SchemaTemplateInstanceWatermarkBag);
}

beforeEach(function (): void {
    new ReflectionClass(SchemaTemplateEmitContextRuntimeStack::class)->setStaticPropertyValue('stack', []);
});

afterEach(function (): void {
    new ReflectionClass(SchemaTemplateEmitContextRuntimeStack::class)->setStaticPropertyValue('stack', []);
});

it('hands the ids to the output service and returns what it builds', function (): void {
    $out = '';
    $run = schemaTemplateNodeCall(['id' => SCHEMA_TEMPLATE_NODE_UUID_A], null, $out);

    expect($out)->toBe('{"@id":"node"}')
        ->and($run['ids'])->toBe([SCHEMA_TEMPLATE_NODE_UUID_A])
        ->and($run['emit'])->toBeNull();
});

it('emits nothing and builds nothing when no id resolves', function (mixed $id): void {
    $out = 'unset';

    expect(schemaTemplateNodeRun(['id' => $id], null, $out))->toBeNull()
        ->and($out)->toBe('');
})->with([
    'absent' => [null],
    'false' => [false],
    'true' => [true],
    'empty string' => [''],
    'blank string' => ['   '],
    'only pipes' => [' | |'],
    'Value of null' => [new Value(null)],
    'Value of false' => [new Value(false)],
    'Value of an empty string' => [new Value('')],
    'empty list' => [[]],
    'unsupported object' => [new stdClass],
]);

it('emits only when the enabled gate passes', function (mixed $enabled, bool $emits): void {
    $out = 'unset';
    $run = schemaTemplateNodeRun(['id' => SCHEMA_TEMPLATE_NODE_UUID_A, 'enabled' => $enabled], null, $out);

    expect($run !== null)->toBe($emits)
        ->and($out)->toBe($emits ? '{"@id":"node"}' : '');
})->with([
    'true' => [true, true],
    'string 1' => ['1', true],
    'string false' => ['false', true],
    'integer 1' => [1, true],
    'integer 5' => [5, true],
    'integer -1' => [-1, true],
    'float 1.0' => [1.0, true],
    'float -1.0' => [-1.0, true],
    'padded text' => ['  yes  ', true],
    'Value of true' => [new Value(true), true],
    'false' => [false, false],
    'null' => [null, false],
    'empty string' => ['', false],
    'blank string' => ['   ', false],
    'integer 0' => [0, false],
    'float 0.0' => [0.0, false],
    'string 0' => ['0', false],
    'Value of false' => [new Value(false), false],
]);

it('emits when the enabled gate is absent', function (): void {
    expect(schemaTemplateNodeRun(['id' => SCHEMA_TEMPLATE_NODE_UUID_A]))->not->toBeNull();
});

it('keeps first-seen order as a list when a duplicate precedes a new id', function (): void {
    expect(schemaTemplateNodeCall(['id' => [SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_B]])['ids'])
        ->toBe([SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_B]);
});

it('trims ids, reads numbers as text and skips blanks', function (): void {
    expect(schemaTemplateNodeCall(['id' => ['  a  ', 42, 1.5, '   ', ' b | c ', null]])['ids'])
        ->toBe(['a', '42', '1.5', 'b | c']);
});

it('trims and skips blank pieces of a pipe-separated id string', function (): void {
    expect(schemaTemplateNodeCall(['id' => '  a | | b  |'])['ids'])->toBe(['a', 'b']);
});

it('reads an entry id, trimmed, and skips an entry whose id is blank or not text', function (): void {
    $padded = Mockery::mock(EntryModel::class);
    $padded->shouldReceive('id')->andReturn('  '.SCHEMA_TEMPLATE_NODE_UUID_A.'  ');

    $blank = Mockery::mock(EntryModel::class);
    $blank->shouldReceive('id')->andReturn('   ');

    $missing = Mockery::mock(EntryModel::class);
    $missing->shouldReceive('id')->andReturn(null);

    expect(schemaTemplateNodeCall(['id' => [$blank, $missing, $padded]])['ids'])->toBe([SCHEMA_TEMPLATE_NODE_UUID_A]);
});

it('resolves database and Eloquent query builders', function (string $builderClass): void {
    $query = Mockery::mock($builderClass);
    $query->shouldReceive('get')->once()->withNoArgs()->andReturn(collect([5 => SCHEMA_TEMPLATE_NODE_UUID_A, 9 => SCHEMA_TEMPLATE_NODE_UUID_B]));

    expect(schemaTemplateNodeCall(['id' => $query])['ids'])->toBe([SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_B]);
})->with([
    'database' => [DatabaseQueryBuilder::class],
    'Eloquent' => [EloquentQueryBuilder::class],
]);

it('reads a keyed collection and a keyed array in order', function (mixed $id): void {
    expect(schemaTemplateNodeCall(['id' => $id])['ids'])->toBe([SCHEMA_TEMPLATE_NODE_UUID_A, SCHEMA_TEMPLATE_NODE_UUID_B]);
})->with([
    'collection' => [new Collection(['x' => SCHEMA_TEMPLATE_NODE_UUID_A, 'y' => SCHEMA_TEMPLATE_NODE_UUID_B])],
    'array' => [['x' => SCHEMA_TEMPLATE_NODE_UUID_A, 'y' => SCHEMA_TEMPLATE_NODE_UUID_B]],
]);

it('passes a valid instance_index as an integer, and drops one that is not', function (mixed $index, ?int $expected): void {
    $context = schemaTemplateNodeCall(['id' => SCHEMA_TEMPLATE_NODE_UUID_A, 'instance_index' => $index])['context'];

    if ($expected === null) {
        expect($context)->not->toHaveKey(SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX);
    } else {
        expect($context[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX] ?? null)->toBe($expected);
    }
})->with([
    'string 2' => ['2', 2],
    'padded string 3' => [' 3 ', 3],
    'integer 4' => [4, 4],
    'string 0' => ['0', 0],
    'string 1' => ['1', 1],
    'string -0.5' => ['-0.5', 0],
    'string 2.7' => ['2.7', 2],
    'string -1' => ['-1', null],
    'integer -1' => [-1, null],
    'text' => ['abc', null],
    'empty string' => ['', null],
    'null' => [null, null],
]);

it('passes type_override names as a unique list, and omits an empty one', function (mixed $override, ?array $expected): void {
    $context = schemaTemplateNodeCall(['id' => SCHEMA_TEMPLATE_NODE_UUID_A, 'type_override' => $override])['context'];

    if ($expected === null) {
        expect($context)->not->toHaveKey(SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE);
    } else {
        expect($context[SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE] ?? null)->toBe($expected);
    }
})->with([
    'pipe string' => ['  Patient | | Person  |', ['Patient', 'Person']],
    'padded single' => ['  Patient  ', ['Patient']],
    'duplicate first' => [['Patient', 'Patient', 'Person'], ['Patient', 'Person']],
    'trimmed list with numbers' => [['  Patient  ', '   ', 5, 1.5, null, new stdClass], ['Patient', '5', '1.5']],
    'keyed collection' => [new Collection(['x' => 'Patient', 'y' => 'Person']), ['Patient', 'Person']],
    'integer' => [5, ['5']],
    'float' => [1.5, ['1.5']],
    'Value' => [new Value('Patient'), ['Patient']],
    'absent' => [null, null],
    'false' => [false, null],
    'empty string' => ['', null],
    'blank string' => ['   ', null],
    'Value of null' => [new Value(null), null],
    'Value of an empty string' => [new Value(''), null],
    'object' => [new stdClass, null],
    'true' => [true, null],
]);

it('carries the live scope into the nested context, without the reserved keys, under tag overrides', function (): void {
    $context = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A, 'instance_index' => '2'],
        new Context([
            'title' => 'Row title',
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX => 9,
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_TYPE_OVERRIDE => ['Stray'],
            SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => 'not a context',
        ])
    )['context'];

    expect($context)->toBe([
        'title' => 'Row title',
        SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_INSTANCE_INDEX => 2,
    ]);
});

it('pulls each row-scope handle that the live scope can read but does not list', function (string $handle): void {
    $context = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        schemaTemplateNodeContext([$handle => 'Row value'], [])
    )['context'];

    expect($context)->toBe([$handle => 'Row value']);
})->with(['activity', 'chief_resident', 'organization', 'participating_sites', 'specialty', 'type']);

it('replaces a listed row-scope handle only when its listed value is empty', function (mixed $listed, mixed $expected): void {
    $context = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        schemaTemplateNodeContext(['organization' => 'Readable'], ['organization' => $listed])
    )['context'];

    expect($context['organization'])->toBe($expected);
})->with([
    'null' => [null, 'Readable'],
    'empty string' => ['', 'Readable'],
    'empty list' => [[], 'Readable'],
    'text' => ['Listed', 'Listed'],
    'zero' => [0, 0],
]);

it('does not pull a row-scope handle whose readable value is empty', function (mixed $readable): void {
    $context = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        schemaTemplateNodeContext(['organization' => $readable], [])
    )['context'];

    expect($context)->toBe([]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'empty list' => [[]],
]);

it('keeps pulling handles after one that is listed and one that is absent', function (): void {
    $context = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        schemaTemplateNodeContext(['activity' => 'Listed', 'type' => 'Row type'], ['activity' => 'Listed'])
    )['context'];

    expect($context)->toBe(['activity' => 'Listed', 'type' => 'Row type']);
});

it('hands over the emit context on the runtime stack first', function (): void {
    $fromStack = schemaTemplateNodeEmitContext();
    SchemaTemplateEmitContextRuntimeStack::push($fromStack);

    $run = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        new Context([SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => schemaTemplateNodeEmitContext()])
    );

    expect($run['emit'])->toBe($fromStack);
});

it('hands over the emit context from the live scope when the stack is empty', function (): void {
    $fromScope = schemaTemplateNodeEmitContext();

    $run = schemaTemplateNodeCall(
        ['id' => SCHEMA_TEMPLATE_NODE_UUID_A],
        new Context([SchemaOutputService::ANTLERS_SCHEMA_TEMPLATE_EMIT_CONTEXT => $fromScope])
    );

    expect($run['emit'])->toBe($fromScope);
});
