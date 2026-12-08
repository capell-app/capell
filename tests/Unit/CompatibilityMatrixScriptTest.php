<?php

declare(strict_types=1);

it('keeps the committed compatibility matrix in step with the repository', function (): void {
    [$exitCode, $output] = compatibilityMatrixRun(dirname(__DIR__, 2), check: true);

    expect($output)->toContain('The compatibility matrix is current.')
        ->and($exitCode)->toBe(0);
});

it('fails the check when a constraint changes and the page is not regenerated', function (): void {
    $root = compatibilityMatrixFixture();

    try {
        [$buildExitCode] = compatibilityMatrixRun($root);
        [$freshExitCode] = compatibilityMatrixRun($root, check: true);

        compatibilityMatrixWriteComposer($root, filament: '^5.14');

        [$staleExitCode, $staleOutput] = compatibilityMatrixRun($root, check: true);

        expect($buildExitCode)->toBe(0)
            ->and($freshExitCode)->toBe(0)
            ->and($staleExitCode)->toBe(1)
            ->and($staleOutput)->toContain('The compatibility matrix is stale.')
            ->and($staleOutput)->toContain('docs/operations/compatibility.json')
            ->and($staleOutput)->toContain('docs/operations/compatibility.md');

        compatibilityMatrixRun($root);

        expect((string) file_get_contents($root . '/docs/operations/compatibility.md'))->toContain('`^5.14` / 5.x');
    } finally {
        compatibilityMatrixDeleteDirectory($root);
    }
});

it('separates PHP versions Composer allows from the versions CI tests', function (): void {
    $root = compatibilityMatrixFixture();

    try {
        compatibilityMatrixRun($root);
        $untested = (string) file_get_contents($root . '/docs/operations/compatibility.md');

        compatibilityMatrixWriteWorkflow($root, ['8.4', '8.5']);
        compatibilityMatrixRun($root);
        $tested = (string) file_get_contents($root . '/docs/operations/compatibility.md');

        expect($untested)->toContain('| PHP 8.4 | Allowed and tested  |')
            ->and($untested)->toContain('| PHP 8.5 | Allowed, not tested |')
            ->and($untested)->not->toContain('PHP 8.3')
            ->and($untested)->toContain('MySQL 8.0, SQLite')
            ->and($untested)->toContain('11 July 2026')
            ->and($tested)->toContain('| PHP 8.5 | Allowed and tested  |');
    } finally {
        compatibilityMatrixDeleteDirectory($root);
    }
});

it('keeps the earlier line row when a new minor becomes current', function (): void {
    $root = compatibilityMatrixFixture();

    try {
        compatibilityMatrixRun($root);

        compatibilityMatrixWriteComposer($root, php: '^8.5', laravel: '^14.0');
        file_put_contents($root . '/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n## v1.1.0 - 2027-01-05\n\n## v1.0.0 - 2026-07-11\n");
        compatibilityMatrixRun($root);

        $matrix = json_decode((string) file_get_contents($root . '/docs/operations/compatibility.json'), true, flags: JSON_THROW_ON_ERROR);

        expect(array_column($matrix['lines'], 'line'))->toBe(['1.1', '1.0'])
            ->and($matrix['lines'][0]['php']['allowed'])->toBe('^8.5')
            ->and($matrix['lines'][0]['laravel']['allowed'])->toBe('^14.0')
            ->and($matrix['lines'][1]['php']['allowed'])->toBe('^8.4')
            ->and($matrix['lines'][1]['laravel']['allowed'])->toBe('^13.0')
            ->and($matrix['lines'][1]['status'])->toBe('earlier line');
    } finally {
        compatibilityMatrixDeleteDirectory($root);
    }
});

function compatibilityMatrixFixture(): string
{
    $root = sys_get_temp_dir() . '/capell-compatibility-matrix-' . bin2hex(random_bytes(8));

    mkdir($root . '/docs/operations', 0777, true);
    mkdir($root . '/.github/workflows', 0777, true);

    compatibilityMatrixWriteComposer($root);
    file_put_contents($root . '/composer.lock', json_encode([
        'packages' => [
            ['name' => 'laravel/framework', 'version' => 'v13.45.0'],
            ['name' => 'filament/filament', 'version' => 'v5.12.5'],
        ],
        'packages-dev' => [],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root . '/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n## v1.0.0 - 2026-07-11\n");
    compatibilityMatrixWriteWorkflow($root, ['8.4']);

    return $root;
}

function compatibilityMatrixWriteComposer(string $root, string $php = '^8.4', string $laravel = '^13.0', string $filament = '^5.12.1'): void
{
    file_put_contents($root . '/composer.json', json_encode([
        'name' => 'capell-app/capell',
        'require' => [
            'php' => $php,
            'laravel/framework' => $laravel,
            'filament/filament' => $filament,
        ],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
}

/**
 * @param  list<string>  $phpVersions
 */
function compatibilityMatrixWriteWorkflow(string $root, array $phpVersions): void
{
    file_put_contents($root . '/.github/workflows/tests.yml', implode("\n", [
        'jobs:',
        '  tests:',
        '    services:',
        '      mysql:',
        '        image: mysql:8.0',
        '    strategy:',
        '      matrix:',
        '        php: [' . implode(', ', $phpVersions) . ']',
        '        laravel: [13.*]',
        '        db: [sqlite]',
        '    steps:',
        '      - uses: shivammathur/setup-php@v2',
        '        with:',
        '          php-version: ${{ matrix.php }}',
        '      - run: vendor/bin/pest',
        '',
    ]));
}

/**
 * @return array{0: int, 1: string}
 */
function compatibilityMatrixRun(string $root, bool $check = false): array
{
    $command = implode(' ', array_filter([
        'CAPELL_COMPATIBILITY_ROOT=' . escapeshellarg($root),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(dirname(__DIR__, 2) . '/scripts/build-compatibility-matrix.php'),
        $check ? '--check' : null,
        '2>&1',
    ]));

    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

function compatibilityMatrixDeleteDirectory(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}
