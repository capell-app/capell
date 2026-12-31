<?php

declare(strict_types=1);

it('keeps the committed compatibility matrix in step with the repository', function (): void {
    $repositoryRoot = dirname(__DIR__, 2);
    $committed = compatibilityMatrixCommittedInputs($repositoryRoot);

    try {
        [$exitCode, $output] = compatibilityMatrixRun($committed ?? $repositoryRoot, check: true);
    } finally {
        compatibilityMatrixDeleteDirectory((string) $committed);
    }

    expect($output)->toContain('The compatibility matrix is current.')
        ->and($exitCode)->toBe(0);
});

it('checks the committed inputs after a job rewrites composer.json for the newest releases', function (): void {
    $root = compatibilityMatrixFixture();
    $before = null;
    $after = null;

    try {
        compatibilityMatrixRun($root);
        compatibilityMatrixCommit($root);

        // The nightly run requires laravel/framework:13.* before `composer update`,
        // which leaves composer.json different from the committed file.
        compatibilityMatrixWriteComposer($root, laravel: '13.*');
        $before = compatibilityMatrixCommittedInputs($root);
        [$rewrittenExitCode, $rewrittenOutput] = compatibilityMatrixRun($before ?? $root, check: true);

        // Committing the new constraint without regenerating the page is still caught.
        compatibilityMatrixCommit($root);
        $after = compatibilityMatrixCommittedInputs($root);
        [$committedExitCode, $committedOutput] = compatibilityMatrixRun($after ?? $root, check: true);

        expect($before)->not->toBeNull()
            ->and($rewrittenOutput)->toContain('The compatibility matrix is current.')
            ->and($rewrittenExitCode)->toBe(0)
            ->and($committedOutput)->toContain('The compatibility matrix is stale.')
            ->and($committedExitCode)->toBe(1);
    } finally {
        compatibilityMatrixDeleteDirectory($root);
        compatibilityMatrixDeleteDirectory((string) $before);
        compatibilityMatrixDeleteDirectory((string) $after);
    }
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

        expect($untested)->toContain('| PHP 8.4 | Supported and tested |')
            ->and($untested)->toContain('| PHP 8.5 | Allowed, not tested  |')
            ->and($untested)->not->toContain('PHP 8.3')
            ->and($untested)->toContain('MySQL 8.0, SQLite')
            ->and($untested)->toContain('11 July 2026')
            ->and($tested)->toContain('| PHP 8.5 | Supported and tested |');
    } finally {
        compatibilityMatrixDeleteDirectory($root);
    }
});

it('says in one table what Capell supports, with the PHP versions and databases the tests run on', function (): void {
    $root = compatibilityMatrixFixture();

    try {
        compatibilityMatrixWriteWorkflow($root, ['8.4', '8.5']);
        compatibilityMatrixRun($root);
        $page = (string) file_get_contents($root . '/docs/operations/compatibility.md');
        $table = explode("\n## ", explode("\n## What Capell supports\n", $page, 2)[1] ?? '', 2)[0];
        preg_match_all('/^\| (\w[^|]*?) +\| (.*?) +\|$/m', $table, $rows);
        $supported = array_combine($rows[1], $rows[2]);

        expect($supported)->toHaveKeys(['PHP', 'Laravel', 'Databases', 'Browsers', 'Windows', 'Hosting', 'Admin language'])
            ->and($supported['PHP'])->toContain('8.4')->toContain('8.5')->not->toContain('8.6')
            ->and($supported['Databases'])->toContain('MySQL 8.0')->not->toContain('PostgreSQL')
            ->and($supported['Browsers'])->toContain('Chrome', 'Edge', 'Firefox', 'Safari')
            ->and($supported['Windows'])->toContain('WSL')
            // Only a host Capell was run on may be named here.
            ->and($supported['Hosting'])->toContain('Laravel Cloud')->not->toMatch('/Forge|Ploi|Vapor|Heroku/i');
    } finally {
        compatibilityMatrixDeleteDirectory($root);
    }
});

it('counts a PHP version that a workflow hands to the workflow that runs the tests', function (): void {
    $root = compatibilityMatrixFixture();

    try {
        file_put_contents($root . '/.github/workflows/other-setups.yml', implode("\n", [
            'jobs:',
            '  next-php:',
            '    uses: ./.github/workflows/tests.yml',
            '    with:',
            "      php-version: '8.5'",
            '',
        ]));
        compatibilityMatrixRun($root);

        expect((string) file_get_contents($root . '/docs/operations/compatibility.md'))->toContain('| PHP 8.5 | Supported and tested |');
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
            ->and($matrix['lines'][1]['status'])->toBe('earlier line')
            ->and((string) file_get_contents($root . '/docs/operations/compatibility.md'))
            ->toMatch('/^\| Capell 1\.0 +\|.*\bNone\b.*Capell 1\.1/m');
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
 * A temporary copy of the matrix inputs as committed at HEAD, or null when Git cannot
 * read the repository (a container that cannot see a worktree's Git directory), in
 * which case the caller checks the working tree.
 *
 * The page describes the committed repository, but the nightly run rewrites
 * composer.json and composer.lock in its checkout to test the newest releases, so the
 * working tree there no longer matches what was committed. When the builder starts
 * reading another file, add its path here; until then this check reports the page stale.
 */
function compatibilityMatrixCommittedInputs(string $repositoryRoot): ?string
{
    $inputs = ['composer.json', 'composer.lock', 'CHANGELOG.md', '.github/workflows', 'docs/operations', 'scripts/test-all'];
    $git = 'git -C ' . escapeshellarg($repositoryRoot);

    exec($git . ' ls-tree -r --name-only HEAD -- ' . implode(' ', array_map(escapeshellarg(...), $inputs)) . ' 2>/dev/null', $paths, $exitCode);

    if ($exitCode !== 0 || $paths === []) {
        return null;
    }

    $copy = sys_get_temp_dir() . '/capell-compatibility-committed-' . bin2hex(random_bytes(8));

    foreach ($paths as $path) {
        $target = $copy . '/' . $path;

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }

        exec($git . ' cat-file blob ' . escapeshellarg('HEAD:' . $path) . ' > ' . escapeshellarg($target) . ' 2>/dev/null', result_code: $exitCode);

        if ($exitCode !== 0) {
            compatibilityMatrixDeleteDirectory($copy);

            return null;
        }
    }

    return $copy;
}

/**
 * Commit the whole fixture as HEAD with plumbing commands, so no hook or signing
 * setting on the machine runs.
 */
function compatibilityMatrixCommit(string $root): void
{
    $git = 'git -C ' . escapeshellarg($root);
    $identity = 'GIT_AUTHOR_NAME=Capell GIT_AUTHOR_EMAIL=tests@capell.test GIT_COMMITTER_NAME=Capell GIT_COMMITTER_EMAIL=tests@capell.test';

    exec(implode(' && ', [
        '(test -d ' . escapeshellarg($root . '/.git') . ' || ' . $git . ' init -q)',
        $git . ' add -A',
        $git . ' update-ref HEAD "$(' . $identity . ' ' . $git . ' commit-tree "$(' . $git . ' write-tree)" -m fixture)"',
    ]) . ' 2>&1', $output, $exitCode);

    if ($exitCode !== 0) {
        throw new RuntimeException('Could not commit the compatibility fixture: ' . implode("\n", $output));
    }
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
