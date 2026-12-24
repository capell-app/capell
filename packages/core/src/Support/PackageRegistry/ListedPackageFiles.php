<?php

declare(strict_types=1);

namespace Capell\Core\Support\PackageRegistry;

use Composer\InstalledVersions;

/**
 * Whether the files of a package on the cached list are still there.
 *
 * Composer deletes a package's files first and writes its new class map seconds later, and Capell's list is built
 * again only after that. Until then a listed package's classes lead to files that are gone.
 */
final class ListedPackageFiles
{
    /** One file check for a package that is where the list says. */
    public static function areGone(string $name, ?string $listedPath): bool
    {
        if ($listedPath === null || is_file($listedPath . '/capell.json')) {
            return false;
        }

        // A site may be built in one folder and served from another, and then no listed path is right.
        $path = InstalledVersions::isInstalled($name) ? InstalledVersions::getInstallPath($name) : null;

        return $path === null || ! is_file($path . '/capell.json');
    }
}
