<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Contracts;

/**
 * Says which asset container holds a file path.
 *
 * The host binds an implementation over its asset index, so a relationship field
 * that stores a bare path can be read as an asset. With none bound, a bare path
 * is left to the other ways of finding an asset.
 */
interface AssetPathIndex
{
    /**
     * The handle of the container that holds a path.
     *
     * @param  string  $path  A path inside a container, such as `people/portrait.jpg`.
     * @return string|null Null when the path is not indexed.
     */
    public function containerForPath(string $path): ?string;
}
