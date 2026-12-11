<?php

declare(strict_types=1);

/*
 * Prints, one per line, each package an application's composer.json requires that a Core
 * package conflicts with at every version ("*"). Core declares that conflict for a package it
 * has retired, such as capell-app/installer, and the upgrade guide tells a site to
 * `composer remove` it. While the requirement stays, Composer cannot install this Core at all.
 *
 * Usage: php scripts/retired-requirements.php <core monorepo path> <application composer.json>
 */

if ($argc !== 3) {
    fwrite(STDERR, "usage: php scripts/retired-requirements.php <core monorepo path> <application composer.json>\n");
    exit(2);
}

$readJson = static function (string $path): array {
    $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

    if (! is_array($decoded)) {
        fwrite(STDERR, "cannot read {$path} as JSON\n");
        exit(2);
    }

    return $decoded;
};

$retired = [];

foreach (glob(rtrim($argv[1], '/') . '/packages/*/composer.json') ?: [] as $manifest) {
    foreach ($readJson($manifest)['conflict'] ?? [] as $package => $constraint) {
        if (trim((string) $constraint) === '*') {
            $retired[strtolower((string) $package)] = true;
        }
    }
}

$application = $readJson($argv[2]);
$required = array_merge(array_keys($application['require'] ?? []), array_keys($application['require-dev'] ?? []));

foreach ($required as $package) {
    if (isset($retired[strtolower((string) $package)])) {
        echo $package, PHP_EOL;
    }
}
