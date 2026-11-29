<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('validates heading, duplicate heading, and HTML id link targets', function (): void {
    $root = documentationLinksFixture([
        'README.md' => <<<'MARKDOWN'
# Top

[First repeated heading](docs/target.md#repeated-heading)
[Second repeated heading](docs/target.md#repeated-heading-1)
[Named HTML section](docs/target.md#named-section)
[This document](#top)
MARKDOWN,
        'docs/target.md' => <<<'MARKDOWN'
# Repeated Heading

# Repeated Heading

<details id="named-section">
    <summary>Named section</summary>
</details>

```
# This fenced heading is not a link target
```
MARKDOWN,
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->mustRun();

        expect($process->getOutput())->toContain('0 broken');
    } finally {
        documentationLinksDeleteDirectory($root);
    }
});

it('reports a missing heading link target', function (): void {
    $root = documentationLinksFixture([
        'README.md' => '[Missing heading](docs/target.md#missing-heading)',
        'docs/target.md' => '# Present heading',
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('README.md:1 -> docs/target.md#missing-heading');
    } finally {
        documentationLinksDeleteDirectory($root);
    }
});

it('ignores bracket-paren text inside inline code but still reports a broken link beside it', function (): void {
    $root = documentationLinksFixture([
        'README.md' => <<<'MARKDOWN'
# Guide

Flag `list['at'](-1)` and ``a[`b`](c)`` wherever they are called.

Flag `list['at'](-1)` and see [the missing page](docs/missing.md) and [`code`](docs/missing-code.md).
MARKDOWN,
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('README.md:5 -> docs/missing.md')
            ->and($process->getErrorOutput())->toContain('README.md:5 -> docs/missing-code.md')
            ->and($process->getErrorOutput())->not->toContain('-> -1')
            ->and($process->getErrorOutput())->not->toContain('-> c');
    } finally {
        documentationLinksDeleteDirectory($root);
    }
});

it('reports an in-product docs link whose page or heading is missing', function (string $url, string $problem): void {
    $root = documentationLinksFixture([
        'docs/admin/setup.md' => '# Admin setup',
        'packages/example/resources/views/help.blade.php' => '<a href="' . $url . '">Help</a>',
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('packages/example/resources/views/help.blade.php:1 -> ' . $url)
            ->and($process->getErrorOutput())->toContain($problem);
    } finally {
        documentationLinksDeleteDirectory($root);
    }
})->with([
    'missing page' => ['https://docs.capell.app/core/upgrading/', 'no such page in docs/'],
    'missing heading' => ['https://docs.capell.app/core/admin/setup/#nothing-here', 'the page has no such heading'],
]);

it('accepts in-product docs links that resolve and links to other documentation sets', function (): void {
    $root = documentationLinksFixture([
        'docs/admin/setup.md' => '# Admin setup',
        'packages/example/config/example.php' => "<?php return ['a' => 'https://docs.capell.app/core/admin/setup/#admin-setup', 'b' => 'https://docs.capell.app/packages/block-library'];",
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->mustRun();

        expect($process->getOutput())->toContain('2 in-product docs links, 0 broken');
    } finally {
        documentationLinksDeleteDirectory($root);
    }
});

/**
 * @param  array<string, string>  $files
 */
function documentationLinksFixture(array $files): string
{
    $root = sys_get_temp_dir() . '/capell-doc-links-' . bin2hex(random_bytes(8));

    foreach ($files as $path => $contents) {
        $file = $root . '/' . $path;
        $directory = dirname($file);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($file, $contents);
    }

    return $root;
}

function documentationLinksProcess(string $root): Process
{
    $process = new Process(
        [PHP_BINARY, dirname(__DIR__, 2) . '/scripts/check-docs-links.php'],
        $root,
        ['CAPELL_DOCS_LINKS_ROOT' => $root],
    );
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);

    return $process;
}

function documentationLinksDeleteDirectory(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }

    rmdir($path);
}
