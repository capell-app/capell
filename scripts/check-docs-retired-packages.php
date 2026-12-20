<?php

declare(strict_types=1);

/**
 * Fails when a document still points readers at a retired package.
 *
 * `composer.json` `replace` lists only the packages this monorepo ships itself,
 * so it cannot name a package retired elsewhere. Retired packages are listed
 * here with the reason, and the check also refuses a retired package that is
 * still required or replaced by the root manifest.
 */
$configuredRepositoryRoot = getenv('CAPELL_DOCS_RETIRED_ROOT') ?: dirname(__DIR__);
$repositoryRoot = realpath($configuredRepositoryRoot);

if ($repositoryRoot === false) {
    fwrite(STDERR, sprintf('Missing repository root: %s%s', $configuredRepositoryRoot, PHP_EOL));

    exit(1);
}

/** @var array<string, string> $retiredPackages slug => where its features live now */
$retiredPackages = [
    'content-sections' => 'Layout Builder',
];

$manifest = json_decode((string) file_get_contents($repositoryRoot . '/composer.json'), true);
$failures = [];

foreach (['require', 'require-dev', 'replace'] as $section) {
    foreach (array_keys($manifest[$section] ?? []) as $name) {
        foreach (array_keys($retiredPackages) as $slug) {
            if ($name === 'capell-app/' . $slug) {
                $failures[] = sprintf('composer.json %s lists retired package %s', $section, $name);
            }
        }
    }
}

$files = [];
// The Boost skills and guidelines ship to every install and are read by its coding agents, so they count as docs.
$documentRoots = [$repositoryRoot . '/docs', ...(glob($repositoryRoot . '/packages/*/resources/boost', GLOB_ONLYDIR) ?: [])];

foreach ($documentRoots as $documentRoot) {
    if (! is_dir($documentRoot)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($documentRoot, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (in_array($file->getExtension(), ['md', 'php'], true)) {
            $files[] = $file->getPathname();
        }
    }
}

$files[] = $repositoryRoot . '/README.md';

foreach ($files as $path) {
    if (! is_file($path)) {
        continue;
    }

    foreach (file($path) ?: [] as $index => $line) {
        foreach ($retiredPackages as $slug => $movedTo) {
            $quoted = preg_quote($slug, '#');

            if (preg_match('#capell-app/' . $quoted . '\b|packages/' . $quoted . '[/)`\s]|\(([^)]*/)?' . $quoted . '\.md#', $line) === 1) {
                $failures[] = sprintf(
                    '%s:%d references retired package "%s" (now part of %s)',
                    ltrim(substr((string) $path, strlen($repositoryRoot)), '/'),
                    $index + 1,
                    $slug,
                    $movedTo,
                );
            }
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);

    exit(1);
}

echo 'No document references a retired package.' . PHP_EOL;
