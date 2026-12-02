<?php

declare(strict_types=1);

/*
 * Prepended (php -d auto_prepend_file=...) so tests that exercise real optional packages, such as
 * tests/Integration/Feature/GuidedSetupPackagesTest.php, can load them from a capell-packages
 * checkout without making them Core Composer dependencies. CAPELL_PACKAGES_ROOT names the checkout.
 */

$root = getenv('CAPELL_PACKAGES_ROOT');
if (! is_string($root) || $root === '' || ! is_dir($root . '/packages')) {
    throw new RuntimeException('optional-packages-autoload: set CAPELL_PACKAGES_ROOT to a capell-packages checkout.');
}

$prefixes = [];
foreach (glob($root . '/packages/*/composer.json') ?: [] as $manifest) {
    $composer = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    foreach ($composer['autoload']['psr-4'] ?? [] as $namespace => $directories) {
        foreach ((array) $directories as $directory) {
            $prefixes[] = [(string) $namespace, rtrim(dirname($manifest) . '/' . $directory, '/') . '/'];
        }
    }
}

if ($prefixes === []) {
    throw new RuntimeException(sprintf('optional-packages-autoload: no packages found under %s/packages.', $root));
}

// Appended, so Core's own Composer autoloader still wins for every class it knows.
spl_autoload_register(static function (string $class) use ($prefixes): void {
    foreach ($prefixes as [$namespace, $directory]) {
        if (str_starts_with($class, $namespace)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
            if (is_file($file)) {
                require $file;

                return;
            }
        }
    }
});
