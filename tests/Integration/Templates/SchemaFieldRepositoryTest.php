<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Mockery\MockInterface;
use Statamic\Fields\Field;
use Statamic\Fields\FieldRepository;
use UAMSWeb\Aether\Schema\Templates\SchemaFieldRepository;

covers(SchemaFieldRepository::class);

/**
 * A repository over one that answers `find()` the given number of times.
 */
function schemaFieldRepositoryOver(int $finds, ?Field $field): SchemaFieldRepository
{
    /** @var FieldRepository&MockInterface $inner */
    $inner = Mockery::mock(FieldRepository::class);
    $inner->shouldReceive('find')->times($finds)->with('set.field')->andReturn($field);

    return new SchemaFieldRepository($inner);
}

beforeEach(function (): void {
    app()->instance('request', Request::create('/'));
});

it('asks for a field every time outside a render', function (): void {
    $repository = schemaFieldRepositoryOver(2, new Field('field', ['type' => 'text']));

    $repository->find('set.field');
    $repository->find('set.field');
});

it('asks once during a render and gives each caller its own copy', function (): void {
    $field = new Field('field', ['type' => 'text']);
    $repository = schemaFieldRepositoryOver(1, $field);
    $render = SchemaFieldRepository::beginRender();

    $first = $repository->find('set.field');
    $second = $repository->find('set.field');

    expect($first)->not->toBe($field)
        ->and($second)->not->toBe($first)
        ->and($second?->handle())->toBe('field');

    SchemaFieldRepository::endRender($render);
});

it('asks once for a field that does not exist', function (): void {
    $repository = schemaFieldRepositoryOver(1, null);
    SchemaFieldRepository::beginRender();

    expect($repository->find('set.field'))->toBeNull()
        ->and($repository->find('set.field'))->toBeNull();
});

it('forgets what it read when the outer render ends', function (): void {
    $repository = schemaFieldRepositoryOver(2, null);
    $outer = SchemaFieldRepository::beginRender();

    // A nested render shares the outer one's reads and cannot end them
    expect(SchemaFieldRepository::beginRender())->toBeNull();
    $repository->find('set.field');
    SchemaFieldRepository::endRender(null);
    $repository->find('set.field');

    SchemaFieldRepository::endRender($outer);
    $repository->find('set.field');
});

it('starts no render without a request', function (): void {
    app()->forgetInstance('request');
    app()->offsetUnset('request');

    expect(SchemaFieldRepository::beginRender())->toBeNull();
});

it('passes computed defaults to the wrapped repository', function (): void {
    $callback = static fn (): string => 'value';
    /** @var FieldRepository&MockInterface $inner */
    $inner = Mockery::mock(FieldRepository::class);
    $inner->shouldReceive('computedDefault')->once()->with('key', $callback);
    $inner->shouldReceive('resolveComputedDefault')->once()->with('key', 'payload')->andReturn('resolved');
    $repository = new SchemaFieldRepository($inner);

    $repository->computedDefault('key', $callback);

    expect($repository->resolveComputedDefault('key', 'payload'))->toBe('resolved');
});
