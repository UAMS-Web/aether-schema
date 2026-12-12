<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Contracts;

/**
 * Looks up the title and description of an occupation code.
 *
 * The host binds an implementation, such as a client of the O*NET web services.
 * With none bound, the O*NET-SOC merger emits the code without a name or
 * description.
 */
interface OccupationOverview
{
    /**
     * The overview of an occupation.
     *
     * @param  string  $socCode  An O*NET-SOC code, such as `17-2051.00`.
     * @return array{title: string, description?: string}|null Null when no overview is available.
     */
    public function overview(string $socCode): ?array;
}
