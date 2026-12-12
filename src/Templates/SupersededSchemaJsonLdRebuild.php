<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Templates;

use RuntimeException;
use Throwable;

/** Signals that a deferred rebuild belongs to an older publish generation. */
final class SupersededSchemaJsonLdRebuild extends RuntimeException
{
    /** The template engine can wrap the original signal in a view exception. */
    public static function isCauseOf(Throwable $exception): bool
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return true;
            }
        }

        return false;
    }
}
