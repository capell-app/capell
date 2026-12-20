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

it('refuses a Boost skill that sends an agent to a retired package', function (string $path): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck([
        $path => 'Sections come from `capell-app/content-sections`.',
    ]);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($path . ':1 references retired package "content-sections" (now part of Layout Builder)');
})->with([
    'skill reference' => 'packages/core/resources/boost/skills/capell-cms-development/references/layout-builder.md',
    'guideline' => 'packages/admin/resources/boost/guidelines/core.blade.php',
]);

it('accepts a Boost skill that names the class Layout Builder still ships', function (): void {
    [$exitCode, $output] = runDocsRetiredPackagesCheck([
        'packages/core/resources/boost/skills/capell-cms-development/references/layout-builder.md' => 'Sections are `Capell\ContentSections\Models\Section`, part of LayoutBuilder.',
    ]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('No document references a retired package.');
});
