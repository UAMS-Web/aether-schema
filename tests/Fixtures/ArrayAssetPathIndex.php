<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tests\Fixtures;

use Illuminate\Database\QueryException;
use RuntimeException;
use UAMSWeb\Aether\Schema\Contracts\AssetPathIndex;

/**
 * An asset index held in an array.
 */
final class ArrayAssetPathIndex implements AssetPathIndex
{
    /**
     * @param  array<string, string>  $containers  Container handle by path.
     * @param  bool  $unavailable  Whether every lookup fails as a missing store does.
     */
    public function __construct(
        private readonly array $containers = [],
        private readonly bool $unavailable = false
    ) {}

    public function containerForPath(string $path): ?string
    {
        if ($this->unavailable) {
            throw new QueryException('assets', 'select', [], new RuntimeException('no such table'));
        }

        return $this->containers[$path] ?? null;
    }
}
