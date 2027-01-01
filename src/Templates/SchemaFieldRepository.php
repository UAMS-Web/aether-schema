<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use ArrayObject;
use Closure;
use Illuminate\Http\Request;
use Statamic\Fields\Field;
use Statamic\Fields\FieldRepository;

final class SchemaFieldRepository extends FieldRepository
{
    private const string RENDER_FIELDS = '_app_schema_render_fields';

    public function __construct(private readonly FieldRepository $repository) {}

    public static function beginRender(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();
        if ($request->attributes->has(self::RENDER_FIELDS)) {
            return null;
        }

        // Referenced fields otherwise rebuild their complete fieldset on every read.
        $request->attributes->set(self::RENDER_FIELDS, new ArrayObject);

        return $request;
    }

    public static function endRender(?Request $request): void
    {
        $request?->attributes->remove(self::RENDER_FIELDS);
    }

    /**
     * Drop the fields kept so far, after a fieldset changes. The request keeps
     * reading through the cache, which starts empty.
     */
    public static function forget(): void
    {
        $fields = app()->bound('request') ? request()->attributes->get(self::RENDER_FIELDS) : null;

        // Emptied in place, so a copy of the request that shares the object is emptied too
        if ($fields instanceof ArrayObject) {
            $fields->exchangeArray([]);
        }
    }

    #[\Override]
    public function find(string $field): ?Field
    {
        $fields = app()->bound('request') ? request()->attributes->get(self::RENDER_FIELDS) : null;
        if (! $fields instanceof ArrayObject) {
            return $this->repository->find($field);
        }

        /** @var ArrayObject<string, Field|null> $fields */
        if (! $fields->offsetExists($field)) {
            $fields[$field] = $this->repository->find($field);
        }

        $prototype = $fields[$field];

        // Statamic changes the returned field's configuration and parent.
        return $prototype === null ? null : clone $prototype;
    }

    #[\Override]
    public function computedDefault(string $key, Closure $callback): void
    {
        $this->repository->computedDefault($key, $callback);
    }

    #[\Override]
    public function resolveComputedDefault(string $key, mixed $payload = null): mixed
    {
        return $this->repository->resolveComputedDefault($key, $payload);
    }
}
