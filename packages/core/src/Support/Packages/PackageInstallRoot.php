<?php

declare(strict_types=1);

namespace Capell\Core\Support\Packages;

use Capell\Core\Facades\CapellCore;
use Symfony\Component\Filesystem\Path;

/**
 * Where an installed Capell package lives in the application, for paths written into the
 * application's own files (Vite imports, Tailwind sources, setup instructions).
 *
 * A split install keeps each package at vendor/<name>. A host installed from the
 * capell-app/capell aggregate has no vendor/capell-app/frontend directory: the foundation
 * packages live inside the aggregate, and Composer reports no install path for the names it
 * replaces. The package registry records where each manifest was found, so it answers then.
 * A location outside the application is never used.
 */
final class PackageInstallRoot
{
    /** Absolute package root; vendor/<name> when nothing better is known. */
    public static function absolute(string $packageName): string
    {
        $vendorRoot = base_path('vendor/' . $packageName);

        if (is_dir($vendorRoot)) {
            return $vendorRoot;
        }

        $applicationRoot = Path::canonicalize(base_path());

        $registered = CapellCore::hasPackage($packageName) ? CapellCore::getPackage($packageName)->path : null;

        if (! is_string($registered) || $registered === '' || ! is_dir($registered)) {
            return $vendorRoot;
        }

        // Only a location inside the application is written into its files, so a source
        // checkout outside it (a monorepo or test skeleton) never leaks into them.
        $registered = rtrim(Path::canonicalize($registered), '/');

        return Path::isBasePath($applicationRoot, $registered) ? $registered : $vendorRoot;
    }

    /** Path of a file inside the package, relative to the application root, with forward slashes. */
    public static function relativeToApplication(string $packageName, string $relativePackagePath): string
    {
        return Path::makeRelative(
            Path::join(self::absolute($packageName), $relativePackagePath),
            Path::canonicalize(base_path()),
        );
    }
}
