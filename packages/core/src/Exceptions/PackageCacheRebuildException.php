<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;
use Throwable;

/** A package was removed as asked, but the list of packages the site boots from still describes the time before. */
final class PackageCacheRebuildException extends RuntimeException
{
    public const string REMEDY = 'Run php artisan capell:package-cache from the application root.';

    public static function afterRemoving(string $package, Throwable $previous): self
    {
        return new self(sprintf("Package '%s' was removed, but the Capell package cache could not be built again. %s", $package, self::REMEDY), previous: $previous);
    }
}
