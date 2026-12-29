<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use UAMSWeb\Aether\Schema\Support\RenderScopedMemo;

covers(RenderScopedMemo::class);

/**
 * A factory that counts how often it runs and answers the given value.
 *
 * @param  int  $runs  Incremented on every call, by reference
 * @return Closure(): mixed
 */
function renderScopedMemoFactory(int &$runs, mixed $answer): Closure
{
    return static function () use (&$runs, $answer): mixed {
        $runs++;

        return $answer;
    };
}

beforeEach(function (): void {
    app()->instance('request', Request::create('/'));
});

it('builds the value every time outside a render', function (): void {
    $runs = 0;

    RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));
    $second = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));

    expect($second)->toBe('value')
        ->and($runs)->toBe(2);
});

it('builds the value once during a render', function (): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();

    $first = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));
    $second = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'other'));

    RenderScopedMemo::end($render);

    expect($first)->toBe('value')
        ->and($second)->toBe('value')
        ->and($runs)->toBe(1);
});

it('keeps a missing result so an absent identifier is looked up once', function (): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();

    $first = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, null));
    $second = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'found later'));

    RenderScopedMemo::end($render);

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and($runs)->toBe(1);
});

it('keeps different keys and different buckets apart', function (): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();

    $a = RenderScopedMemo::remember('bucket', 'a', renderScopedMemoFactory($runs, 'A'));
    $b = RenderScopedMemo::remember('bucket', 'b', renderScopedMemoFactory($runs, 'B'));
    $otherBucket = RenderScopedMemo::remember('other', 'a', renderScopedMemoFactory($runs, 'C'));

    RenderScopedMemo::end($render);

    expect([$a, $b, $otherBucket])->toBe(['A', 'B', 'C'])
        ->and($runs)->toBe(3);
});

it('forgets everything when the render ends, so the next one reads fresh content', function (): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();
    RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'before'));
    RenderScopedMemo::end($render);

    $next = RenderScopedMemo::begin();
    $value = RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'after'));
    RenderScopedMemo::end($next);

    expect($value)->toBe('after')
        ->and($runs)->toBe(2);
});

it('lets a nested render share the outer one and not end it', function (): void {
    $runs = 0;
    $outer = RenderScopedMemo::begin();

    expect(RenderScopedMemo::begin())->toBeNull();

    RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));
    RenderScopedMemo::end(null);
    RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));

    expect($runs)->toBe(1);

    RenderScopedMemo::end($outer);
    RenderScopedMemo::remember('bucket', 'key', renderScopedMemoFactory($runs, 'value'));

    expect($runs)->toBe(2);
});

it('starts no render without a request', function (): void {
    app()->forgetInstance('request');
    app()->offsetUnset('request');

    expect(RenderScopedMemo::begin())->toBeNull();
});

it('builds a value for an object once during a render and once per object', function (): void {
    $runs = 0;
    $one = new stdClass;
    $two = new stdClass;
    $render = RenderScopedMemo::begin();

    $first = RenderScopedMemo::rememberFor($one, 'bucket', renderScopedMemoFactory($runs, 'one'));
    $again = RenderScopedMemo::rememberFor($one, 'bucket', renderScopedMemoFactory($runs, 'changed'));
    $other = RenderScopedMemo::rememberFor($two, 'bucket', renderScopedMemoFactory($runs, 'two'));
    $otherBucket = RenderScopedMemo::rememberFor($one, 'other', renderScopedMemoFactory($runs, 'three'));

    RenderScopedMemo::end($render);

    expect([$first, $again, $other, $otherBucket])->toBe(['one', 'one', 'two', 'three'])
        ->and($runs)->toBe(3);
});

it('builds a value for an object every time outside a render', function (): void {
    $runs = 0;
    $subject = new stdClass;

    RenderScopedMemo::rememberFor($subject, 'bucket', renderScopedMemoFactory($runs, 'value'));
    RenderScopedMemo::rememberFor($subject, 'bucket', renderScopedMemoFactory($runs, 'value'));

    expect($runs)->toBe(2);
});

it('forgets what it kept for an object when the render ends', function (): void {
    $runs = 0;
    $subject = new stdClass;
    $render = RenderScopedMemo::begin();
    RenderScopedMemo::rememberFor($subject, 'bucket', renderScopedMemoFactory($runs, 'before'));
    RenderScopedMemo::end($render);

    $next = RenderScopedMemo::begin();
    $value = RenderScopedMemo::rememberFor($subject, 'bucket', renderScopedMemoFactory($runs, 'after'));
    RenderScopedMemo::end($next);

    expect($value)->toBe('after')
        ->and($runs)->toBe(2);
});

it('keeps apart a bucket and key that join to the same text as another pair', function (string $otherBucket, string $otherKey): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();

    $first = RenderScopedMemo::remember('ab', 'c', renderScopedMemoFactory($runs, 'first'));
    $second = RenderScopedMemo::remember($otherBucket, $otherKey, renderScopedMemoFactory($runs, 'second'));

    RenderScopedMemo::end($render);

    expect([$first, $second])->toBe(['first', 'second']);
})->with([
    'bucket then key' => ['a', 'bc'],
    'key then bucket' => ['b', 'ca'],
]);

it('never puts a per-object bucket in the slot of a keyed value', function (string $bucket, string $key, string $objectBucket): void {
    $runs = 0;
    $render = RenderScopedMemo::begin();

    RenderScopedMemo::remember($bucket, $key, renderScopedMemoFactory($runs, 'keyed'));
    $answer = RenderScopedMemo::rememberFor(new stdClass, $objectBucket, renderScopedMemoFactory($runs, 'per object'));

    RenderScopedMemo::end($render);

    expect($answer)->toBe('per object');
})->with([
    'the object bucket spells a keyed slot' => ['bucket', 'key', "bucket\0key"],
    'the key spells the object marker' => ['bucket', "object\0", 'bucket'],
]);
