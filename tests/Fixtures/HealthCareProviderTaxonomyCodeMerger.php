<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tests\Fixtures;

use UAMSWeb\Aether\Shared\Contracts\SchemaIdentifierMergerInterface;

/**
 * Stands in for the merger of the same short name that another add-on registers.
 */
final class HealthCareProviderTaxonomyCodeMerger implements SchemaIdentifierMergerInterface
{
    public function sourceKey(): string
    {
        return 'health_care_provider_taxonomy_code';
    }

    public function buildFragment(string $value): array
    {
        return ['identifier' => ['@type' => 'PropertyValue', 'value' => $value]];
    }
}
