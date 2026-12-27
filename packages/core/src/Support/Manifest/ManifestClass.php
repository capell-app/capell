<?php

declare(strict_types=1);

namespace Capell\Core\Support\Manifest;

use Composer\Autoload\ClassLoader;

/**
 * Whether a class a manifest names is there, without loading it.
 *
 * Every process reads the manifests of all installed packages while it starts. Loading the classes they name
 * would keep the code of each in memory, though most processes run none of them.
 *
 * @internal
 */
final class ManifestClass
{
    /** @phpstan-assert-if-true class-string $class */
    public static function exists(string $class): bool
    {
        if (class_exists($class, autoload: false)) {
            return true;
        }

        // Capell also registers Composer loaders without a vendor directory, which
        // Composer's registered-loaders list omits.
        foreach (spl_autoload_functions() as $callback) {
            $loader = is_array($callback) ? $callback[0] : null;

            if ($loader instanceof ClassLoader && $loader->findFile($class) !== false) {
                return true;
            }
        }

        // Another kind of autoloader may still know it.
        return @class_exists($class);
    }
}
