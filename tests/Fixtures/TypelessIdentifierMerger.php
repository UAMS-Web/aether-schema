<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tests\Fixtures;

use UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface;

/**
 * A merger whose identifier names no `@type`, which a node cannot carry as a property value.
 */
final class TypelessIdentifierMerger implements SchemaIdentifierMergerInterface
{
    public function sourceKey(): string
    {
        return 'typeless_code';
    }

    public function buildFragment(string $value): array
    {
        return ['identifier' => ['value' => $value]];
    }
}
