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
use UAMSWeb\Aether\Schema\Tests\TestCase;

pest()->extend(TestCase::class)->in('Integration');

/**
 * Point every Stache store at a new directory, so a test can save collections
 * and taxonomies without sharing a path with a parallel worker.
 *
 * @return string The directory, for the test to delete afterwards.
 */
function isolateStache(): string
{
    $directory = sys_get_temp_dir().'/aether-schema-stache-'.uniqid('', true);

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
