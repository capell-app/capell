<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * @param  array<string, string>  $files  path relative to the fixture root => contents
 * @return array{int, string}
 */
function runDocsRetiredPackagesCheck(array $files): array
{
    $root = sys_get_temp_dir() . '/capell-docs-retired-' . bin2hex(random_bytes(6));

    try {
        foreach (['composer.json' => '{"require": {}}', 'docs/index.md' => '# Docs', ...$files] as $path => $contents) {
            File::ensureDirectoryExists(dirname($root . '/' . $path));
            file_put_contents($root . '/' . $path, $contents);
        }

        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/check-docs-retired-packages.php'], $root, ['CAPELL_DOCS_RETIRED_ROOT' => $root]);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $process->setTimeout(300);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    } finally {
        File::deleteDirectory($root);
    }
}

it('finds no retired package in this repository', function (): void {
    $process = new Process([PHP_BINARY, 'scripts/check-docs-retired-packages.php'], dirname(__DIR__, 2));
    $process->setTimeout(300);

    $process->mustRun();

    expect($process->getOutput())->toContain('No document references a retired package.');
});

it('refuses a page or skill that sends its reader to a retired package', function (string $path): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck([
        $path => 'Sections come from `capell-app/content-sections`.',
    ]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($path . ':1 references retired package "content-sections" (now part of Layout Builder)');
})->with([
    'skill reference' => 'packages/core/resources/boost/skills/capell-cms-development/references/layout-builder.md',
    'guideline' => 'packages/admin/resources/boost/guidelines/core.blade.php',
    'package guide' => 'packages/core/docs/content-management.md',
    'package README' => 'packages/core/README.md',
]);

it('refuses a guide that offers a package merged into Layout Builder', function (string $line, string $package): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck(['docs/getting-started/types.md' => $line]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain(sprintf('docs/getting-started/types.md:1 references retired package "%s" (now part of Layout Builder)', $package));
})->with([
    'by its name' => ['Block types come from the optional Block Library package.', 'block-library'],
    'by its former name for sections' => ['Compose the page with Content Sections.', 'content-sections'],
    'by its Composer name' => ['Run `composer require capell-app/hero`.', 'hero'],
    'as a package in any case' => ['### Hero Package', 'hero'],
    'as an extension in any case' => ['Install the content sections extension first.', 'content-sections'],
    'by its folder at the end of a sentence' => ['The widgets are in packages/block-library.', 'block-library'],
    'by a link into its repository' => ['See https://github.com/capell-app/hero#install.', 'hero'],
    'beside the package it is part of' => ['Use the Layout Builder widgets and Block Library blocks.', 'block-library'],
]);

it('lets a guide use ordinary words and say where a merged package went', function (string $line): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck(['docs/getting-started/types.md' => $line]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('No document references a retired package.');
})->with([
    'the package it is part of' => ['Block Library is part of Layout Builder.'],
    'the upgrade guide' => ['Still have Content Sections? See [Upgrading](../operations/upgrading.md).'],
    'a hero on a page' => ['Put a hero above the content sections of the page.'],
    'another package with a longer name' => ['Run `composer require capell-app/hero-studio`.'],
]);

it('lets the upgrade guide say what to do with a merged package', function (): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck([
        'docs/operations/upgrading.md' => 'Block Library is part of Layout Builder: run `composer remove capell-app/block-library`.',
    ]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('No document references a retired package.');
});

it('refuses an upgrade guide that adds a merged package', function (string $command): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck(['docs/operations/upgrading.md' => $command]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('references retired package "content-sections" (now part of Layout Builder)');
})->with([
    'on one line' => ['Run `composer require capell-app/admin capell-app/content-sections`.'],
    'on a line of its own' => ["composer require capell-app/admin \\\n    capell-app/content-sections"],
]);

it('accepts a Boost skill that names the class Layout Builder still ships', function (): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck([
        'packages/core/resources/boost/skills/capell-cms-development/references/layout-builder.md' => 'Sections are `Capell\ContentSections\Models\Section`, part of LayoutBuilder.',
    ]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('No document references a retired package.');
});
