<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tests\Support;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\SchemaOutputCollaborators;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Reaches a `SchemaOutputService` method that is not public, wherever it now lives.
 *
 * Stands in for `ReflectionMethod`: the method is found on the service itself or on
 * the collaborator it was moved to, and invoked on that owner with the same arguments.
 */
final readonly class SchemaOutputMethod
{
    /**
     * @param  object|string  $target  The service, or its class name; the owner is resolved per invocation
     * @param  string  $method  The method name as it was on the service before the split
     */
    public function __construct(object|string $target, private string $method)
    {
        unset($target);
    }

    /**
     * Kept so a call site written for `ReflectionMethod` still reads the same.
     */
    public function setAccessible(bool $accessible): void
    {
        unset($accessible);
    }

    /**
     * Invoke the method on its owner.
     */
    public function invoke(?object $object = null, mixed ...$arguments): mixed
    {
        return $this->invokeArgs($object, $arguments);
    }

    /**
     * Invoke the method on its owner with an argument list.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    public function invokeArgs(?object $object = null, array $arguments = []): mixed
    {
        $owner = $this->owner($object);

        $declaring = $owner instanceof SchemaOutputService ? SchemaOutputService::class : $owner;

        return new ReflectionMethod($declaring, $this->method)->invokeArgs($owner, $arguments);
    }

    /**
     * A private constant of the service, wherever it now lives.
     */
    public static function constant(string $name): mixed
    {
        $classes = [SchemaOutputService::class];

        foreach (new ReflectionClass(SchemaOutputCollaborators::class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && class_exists($type->getName())) {
                $classes[] = $type->getName();
            }
        }

        foreach ($classes as $class) {
            $reflected = new ReflectionClass($class);

            if ($reflected->hasConstant($name)) {
                return $reflected->getConstant($name);
            }
        }

        throw new InvalidArgumentException('No SchemaOutputService class holds the constant '.$name.'.');
    }

    /**
     * The object that now holds the method: the service, or the collaborator that took it.
     */
    private function owner(?object $service): object
    {
        if (! $service instanceof SchemaOutputService) {
            throw new InvalidArgumentException('SchemaOutputMethod needs the service to invoke '.$this->method.' on.');
        }

        if (method_exists($service, $this->method)) {
            return $service;
        }

        $parts = new ReflectionMethod(SchemaOutputService::class, 'parts')->invoke($service);

        if ($parts instanceof SchemaOutputCollaborators) {
            foreach (get_object_vars($parts) as $part) {
                if (is_object($part) && method_exists($part, $this->method)) {
                    return $part;
                }
            }
        }

        throw new InvalidArgumentException('No SchemaOutputService collaborator holds '.$this->method.'.');
    }
}
