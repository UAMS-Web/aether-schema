<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use Mockery\MockInterface;
use Statamic\Facades\Blink;
use Statamic\Facades\Stache;
use UAMSWeb\Aether\Schema\Tests\Support\TemporaryPaths;
use UAMSWeb\Aether\Schema\Tests\TestCase;

pest()->extend(TestCase::class)->in('Integration');

/**
 * Find a method of the resolver, wherever the relationship collaborators now keep it.
 *
 * The resolver delegates most of its work to the collaborators of
 * `RelationshipCollaborators`; a test that exercises one of their methods
 * directly reaches it through here and calls the closure with the arguments.
 *
 * @return Closure(mixed ...): mixed
 */
function relationshipHelper(object $resolver, string $method): Closure
{
    $holder = new ReflectionMethod($resolver, 'parts')->invoke($resolver);
    $owner = $resolver;

    foreach (is_object($holder) ? get_object_vars($holder) : [] as $part) {
        if (is_object($part) && method_exists($part, $method)) {
            $owner = $part;

            break;
        }
    }

    $reflected = new ReflectionMethod($owner, $method);

    return fn (mixed ...$arguments): mixed => $reflected->invoke($owner, ...$arguments);
}

/**
 * Point every Stache store at a new directory, so a test can save collections
 * and taxonomies without sharing a path with a parallel worker.
 *
 * @return string The directory, which the test case removes when the test ends.
 */
function isolateStache(): string
{
    $directory = TemporaryPaths::make('aether-schema-stache');

    config()->set('cache.default', 'array');

    foreach (Stache::stores() as $key => $store) {
        $store->directory($directory.'/'.$key);
    }

    Stache::clear();
    Blink::flush();

    return $directory;
}

/**
 * A Mockery double that static analysis reads as the class it stands in for.
 *
 * @template T of object
 *
 * @param  class-string<T>  $class
 * @return T&MockInterface
 */
function double(string $class): MockInterface
{
    /** @var T&MockInterface $double */
    $double = Mockery::mock($class);

    return $double;
}

/**
 * Narrow a value to the expected class, failing by name when it is something else.
 *
 * @template TExpected of object
 *
 * @param  class-string<TExpected>  $expected  The class or interface required.
 * @param  mixed  $value  The value to narrow.
 * @param  string  $subject  What the value is, for the failure message.
 * @return TExpected
 */
function mustBe(string $expected, mixed $value, string $subject): object
{
    if (! $value instanceof $expected) {
        throw new RuntimeException(sprintf('Expected %s to be a %s, got %s.', $subject, $expected, get_debug_type($value)));
    }

    return $value;
}

/**
 * Narrow a value to a string, failing by name when it is not one.
 */
function mustBeString(mixed $value, string $subject): string
{
    if (! is_string($value)) {
        throw new RuntimeException(sprintf('Expected %s to be a string, got %s.', $subject, get_debug_type($value)));
    }

    return $value;
}

/**
 * Narrow a value to an array, failing by name when it is not one.
 *
 * @return array<array-key, mixed>
 */
function mustBeArray(mixed $value, string $subject): array
{
    if (! is_array($value)) {
        throw new RuntimeException(sprintf('Expected %s to be an array, got %s.', $subject, get_debug_type($value)));
    }

    return $value;
}

/**
 * Narrow a value to an array keyed only by strings, failing by name when it is not one.
 *
 * @return array<string, mixed>
 */
function mustBeStringKeyed(mixed $value, string $subject): array
{
    $narrowed = [];

    foreach (mustBeArray($value, $subject) as $key => $item) {
        if (! is_string($key)) {
            throw new RuntimeException(sprintf('Expected every key of %s to be a string, got %s.', $subject, get_debug_type($key)));
        }

        $narrowed[$key] = $item;
    }

    return $narrowed;
}
