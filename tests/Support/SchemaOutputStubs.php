<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tests\Support;

use Closure;
use InvalidArgumentException;
use Mockery;
use Mockery\Expectation;
use Mockery\MockInterface;
use ReflectionClass;
use ReflectionProperty;
use UAMSWeb\Aether\Schema\Templates\JsonLdCompositionProfiler;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdAtIdDeduplication;
use UAMSWeb\Aether\Schema\Templates\SchemaJsonLdSchemaObjectEmissionCoordinator;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Stubs a method of `SchemaOutputService` wherever it now lives.
 *
 * A method the service still declares is stubbed on the service. A method that moved to a
 * collaborator is stubbed on that collaborator, which the service wires as a partial mock
 * the first time one is stubbed, so every class that calls it reaches the stub.
 */
final class SchemaOutputStubs
{
    /**
     * Replace a method's body on the service or on the collaborator that holds it.
     *
     * @param  SchemaOutputService&MockInterface  $service  A partial mock of the service
     */
    public static function stub(SchemaOutputService&MockInterface $service, string $method, Closure $body): void
    {
        self::on($service, $method)->andReturnUsing($body);
    }

    /**
     * Start an expectation for a method on the service or on the collaborator that holds it.
     *
     * @param  SchemaOutputService&MockInterface  $service  A partial mock of the service
     *
     * @phpstan-return Expectation
     */
    public static function on(SchemaOutputService&MockInterface $service, string $method): mixed
    {
        /** @var Expectation $expectation */
        $expectation = self::ownerOf($service, $method)->shouldReceive($method);

        return $expectation;
    }

    /**
     * The service when it declares the method, otherwise the partial-mock collaborator that does.
     */
    private static function ownerOf(SchemaOutputService&MockInterface $service, string $method): MockInterface
    {
        $parts = self::parts($service);

        foreach (get_object_vars($parts) as $part) {
            if ($part instanceof MockInterface && method_exists($part, $method)) {
                return $part;
            }
        }

        if (method_exists(SchemaOutputService::class, $method)) {
            return $service;
        }

        throw new InvalidArgumentException('No SchemaOutputService collaborator holds '.$method.'.');
    }

    /**
     * The service's collaborators, rebuilt once with each one wrapped in a partial mock.
     */
    private static function parts(SchemaOutputService&MockInterface $service): SchemaOutputCollaborators
    {
        $property = new ReflectionProperty(SchemaOutputService::class, 'collaborators');
        $current = $property->getValue($service);

        if ($current instanceof SchemaOutputCollaborators && $current->progress instanceof MockInterface) {
            return $current;
        }

        $read = fn (string $name): mixed => new ReflectionProperty(SchemaOutputService::class, $name)->getValue($service);

        $parts = SchemaOutputCollaborators::make(
            mustBe(SchemaJsonLdAtIdDeduplication::class, $read('jsonLdAtIdDeduplication'), 'the deduplication'),
            mustBe(SchemaJsonLdSchemaObjectEmissionCoordinator::class, $read('schemaObjectEmissionCoordinator'), 'the emission coordinator'),
            mustBe(JsonLdCompositionProfiler::class, $read('jsonLdCompositionProfiler'), 'the profiler'),
            self::callable($service, 'schemaObjectEntryToNode'),
            self::callable($service, 'entryIdToNodeId'),
            self::wrap(...),
        );

        $property->setValue($service, $parts);

        return $parts;
    }

    /**
     * A first-class callable for one of the service's methods that dispatches through the mock, so a stub on it is seen.
     */
    private static function callable(SchemaOutputService $service, string $method): Closure
    {
        $make = Closure::bind(fn (): Closure => $this->{$method}(...), $service, SchemaOutputService::class);

        return $make instanceof Closure ? $make() : throw new InvalidArgumentException('Cannot bind '.$method.'.');
    }

    /**
     * Wrap a built collaborator in a partial mock over the same constructor arguments.
     */
    private static function wrap(object $built): object
    {
        $class = new ReflectionClass($built);
        $arguments = [];

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $arguments[] = new ReflectionProperty($class->getName(), $parameter->getName())->getValue($built);
        }

        return Mockery::mock($class->getName(), $arguments)->makePartial()->shouldAllowMockingProtectedMethods();
    }
}
