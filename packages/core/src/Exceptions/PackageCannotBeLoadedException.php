<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** A package this site should have cannot be loaded, and it is not being removed or added. */
final class PackageCannotBeLoadedException extends RuntimeException
{
    public static function named(string $package, string $what): self
    {
        return new self(sprintf(
            'The package [%1$s] cannot be loaded: %2$s is missing or cannot be read. Run composer reinstall %1$s, then php artisan capell:package-cache.',
            $package,
            $what,
        ));
    }
}
