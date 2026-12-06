<?php

declare(strict_types=1);

/**
 * Fail when a foundation package's Composer floor on a sibling admits a sibling
 * release that lacks a class the package uses. See SiblingFloorConstraints.
 *
 * Needs the repository's release tags (`git fetch --tags`, or a full-depth checkout).
 *
 * Usage: php scripts/check-sibling-floor-constraints.php
 */

use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/SiblingFloorConstraints.php';

$root = dirname(__DIR__);

$git = static function (array $arguments) use ($root): Process {
    $process = new Process(['git', ...$arguments], $root);
    $process->run();

    return $process;
};

$tags = $git(['tag', '--list', '*/v*']);

if (! $tags->isSuccessful()) {
    fwrite(STDERR, 'Could not list release tags: ' . $tags->getErrorOutput() . PHP_EOL);

    exit(2);
}

$tagList = array_values(array_filter(explode("\n", trim($tags->getOutput()))));

if ($tagList === []) {
    fwrite(STDERR, 'No release tags found. Fetch them with `git fetch --tags` before running this check.' . PHP_EOL);

    exit(2);
}

/** @var array<string, array<string, true>> $filesByTagAndPackage One `git ls-tree` per tag and package. */
$filesByTagAndPackage = [];

$failures = SiblingFloorConstraints::failures(
    $root,
    static fn (): array => $tagList,
    static function (string $tag, string $path) use ($git, &$filesByTagAndPackage): bool {
        $packageSource = implode('/', array_slice(explode('/', $path), 0, 3));
        $key = $tag . ':' . $packageSource;

        if (! isset($filesByTagAndPackage[$key])) {
            $listing = $git(['ls-tree', '-r', '--name-only', $tag, '--', $packageSource]);
            $filesByTagAndPackage[$key] = $listing->isSuccessful()
                ? array_fill_keys(array_filter(explode("\n", $listing->getOutput())), true)
                : [];
        }

        return isset($filesByTagAndPackage[$key][$path]);
    },
);

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);

    exit(1);
}

fwrite(STDOUT, 'Every sibling floor admits only releases that contain the sibling classes each package uses.' . PHP_EOL);
