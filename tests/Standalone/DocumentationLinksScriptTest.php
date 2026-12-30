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

it('refuses a guide that prints our own mark for an unchecked statement', function (): void {
    $root = documentationLinksFixture([
        'README.md' => '# Top',
        'docs/guide.md' => "# Guide\n\n`believed:` the files are kept after a deploy.",
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('docs/guide.md:3 -> believed:');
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

it('reads code spans across wrapped lines and fences by their opening run', function (): void {
    $root = documentationLinksFixture([
        'README.md' => <<<'MARKDOWN'
# Guide

text `start
end` [wrapped](docs/missing-wrapped.md) `k`

\`escaped [escaped](docs/missing-escaped.md) `code`

```npm test```
[after inline fence](docs/missing-inline-fence.md)

~~~
```
[inside tilde](docs/inside-tilde.md)
~~~
[after tilde](docs/missing-after-tilde.md)

````md
```
[inside four](docs/inside-four.md)
```
````
[after four](docs/missing-after-four.md)

Wrapped `code with
[not a link](docs/not-a-link.md)` here.
MARKDOWN,
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        $errors = $process->getErrorOutput();

        expect($process->getExitCode())->toBe(1)
            ->and($errors)->toContain('README.md:4 -> docs/missing-wrapped.md')
            ->and($errors)->toContain('README.md:6 -> docs/missing-escaped.md')
            ->and($errors)->toContain('README.md:9 -> docs/missing-inline-fence.md')
            ->and($errors)->toContain('README.md:15 -> docs/missing-after-tilde.md')
            ->and($errors)->toContain('README.md:22 -> docs/missing-after-four.md')
            ->and($errors)->not->toContain('inside-tilde.md')
            ->and($errors)->not->toContain('inside-four.md')
            ->and($errors)->not->toContain('not-a-link.md');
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

it('reports a link into the private packages repository', function (string $line, string $address, int $lineNumber = 2): void {
    $root = documentationLinksFixture([
        'README.md' => "[Public package](https://github.com/capell-app/layout-builder/blob/main/README.md)\n" . $line,
    ]);

    try {
        $process = documentationLinksProcess($root);

        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('README.md:' . $lineNumber . ' -> ' . $address . ' (readers cannot open that repository')
            ->and($process->getErrorOutput())->not->toContain('README.md:1')
            ->and($process->getOutput())->toContain('1 broken');
    } finally {
        documentationLinksDeleteDirectory($root);
    }
})->with([
    'a link' => ['[Private monorepo](https://github.com/capell-app/capell-packages/blob/main/README.md)', 'https://github.com/capell-app/capell-packages/blob/main/README.md'],
    'a bare address' => ['See https://github.com/capell-app/capell-packages for the source.', 'https://github.com/capell-app/capell-packages'],
    'a reference definition' => ['[packages]: http://www.github.com/capell-app/capell-packages/issues', 'http://www.github.com/capell-app/capell-packages/issues'],
    'a clone address' => ['Clone <https://github.com/capell-app/capell-packages.git> first.', 'https://github.com/capell-app/capell-packages.git'],
    'a clone command' => ['Run `git clone git@github.com:capell-app/capell-packages.git` first.', 'git@github.com:capell-app/capell-packages.git'],
    'a command in a fenced block' => ["```sh\ngit clone git@github.com:capell-app/capell-packages.git\n```", 'git@github.com:capell-app/capell-packages.git', 3],
]);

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
