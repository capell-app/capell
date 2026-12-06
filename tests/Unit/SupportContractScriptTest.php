<?php

declare(strict_types=1);

it('passes when manifests docs docker and workflows share the supported runtime contract', function (): void {
    $fixture = supportContractFixture();

    try {
        supportContractWriteComposer($fixture['root'] . '/composer.json', 'capell-app/capell', [
            'php' => '^8.4',
            'laravel/framework' => '^13.0',
        ]);
        supportContractWriteComposer($fixture['root'] . '/packages/core/composer.json', 'capell-app/core', [
            'php' => '^8.4',
            'illuminate/database' => '^13.0',
            'illuminate/support' => '^13.0',
        ]);
        supportContractWriteComposer($fixture['root'] . '/packages/installer/composer.json', 'capell-app/installer', [
            'php' => '^8.4',
            'capell-app/core' => '^1.0',
        ]);
        supportContractWriteEnvironmentFiles($fixture['root']);

        [$exitCode, $output] = supportContractRun($fixture['root']);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('Capell support contract is aligned');
    } finally {
        supportContractDeleteDirectory($fixture['root']);
    }
});

it('accepts a package that relies on a patch-level capell-app/core 1.x floor for the runtime contract', function (string $constraint, bool $accepted): void {
    $fixture = supportContractFixture();

    try {
        supportContractWriteComposer($fixture['root'] . '/composer.json', 'capell-app/capell', [
            'php' => '^8.4',
            'laravel/framework' => '^13.0',
        ]);
        supportContractWriteComposer($fixture['root'] . '/packages/installer/composer.json', 'capell-app/installer', [
            'php' => '^8.4',
            'capell-app/core' => $constraint,
        ]);
        supportContractWriteEnvironmentFiles($fixture['root']);

        [$exitCode, $output] = supportContractRun($fixture['root']);

        expect($exitCode)->toBe($accepted ? 0 : 1)
            ->and(str_contains($output, 'capell-app/installer must declare the Laravel support contract'))->toBe(! $accepted);
    } finally {
        supportContractDeleteDirectory($fixture['root']);
    }
})->with([
    'minor floor' => ['^1.0', true],
    'patch floor' => ['^1.0.83', true],
    'another major' => ['^2.0', false],
    'any version' => ['*', false],
]);

it('reports support contract drift', function (): void {
    $fixture = supportContractFixture();

    try {
        supportContractWriteComposer($fixture['root'] . '/composer.json', 'capell-app/capell', [
            'php' => '^8.3',
            'laravel/framework' => '^12.0',
        ]);
        supportContractWriteEnvironmentFiles($fixture['root'], dockerPhpVersion: '8.3');

        [$exitCode, $output] = supportContractRun($fixture['root']);

        expect($exitCode)->toBe(1)
            ->and($output)->toContain('Capell support contract is out of sync')
            ->and($output)->toContain('capell-app/capell must require php ^8.4')
            ->and($output)->toContain('capell-app/capell must require laravel/framework ^13.0')
            ->and($output)->toContain('.docker/Dockerfile must install PHP 8.4 packages');
    } finally {
        supportContractDeleteDirectory($fixture['root']);
    }
});

/**
 * @return array{root: string}
 */
function supportContractFixture(): array
{
    $root = sys_get_temp_dir() . '/capell-support-contract-' . bin2hex(random_bytes(8));

    mkdir($root . '/packages/core', 0777, true);
    mkdir($root . '/packages/installer', 0777, true);

    return ['root' => $root];
}

/**
 * @param  array<string, string>  $requires
 */
function supportContractWriteComposer(string $path, string $name, array $requires): void
{
    $directory = dirname($path);

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    file_put_contents($path, json_encode([
        'name' => $name,
        'require' => $requires,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
}

function supportContractWriteEnvironmentFiles(
    string $root,
    string $dockerPhpVersion = '8.4',
    string $dockerMemoryLimit = '1G',
): void {
    mkdir($root . '/docs/getting-started', 0777, true);
    mkdir($root . '/.docker/php', 0777, true);
    mkdir($root . '/.github/workflows', 0777, true);

    $installDocs = implode("\n", [
        '| Runtime | Requirement |',
        '| --- | --- |',
        '| PHP | 8.4+ |',
        '| Laravel | 13.x |',
    ]);

    file_put_contents($root . '/docs/getting-started/install.md', $installDocs);
    file_put_contents($root . '/docs/getting-started/quickstart.md', $installDocs);
    file_put_contents($root . '/.docker/Dockerfile', "RUN apt-get install php{$dockerPhpVersion}\nCOPY php/php.ini /etc/php/{$dockerPhpVersion}/cli/conf.d/99-capell.ini\n");
    file_put_contents($root . '/.docker/php/php.ini', sprintf('memory_limit = %s%s', $dockerMemoryLimit, PHP_EOL));
    file_put_contents($root . '/.github/workflows/test-fast-pr.yml', "matrix:\n  include:\n    - php: 8.4\n      laravel: 13.*\n");
    file_put_contents($root . '/.github/workflows/test-full.yml', "matrix:\n  include:\n    - php: 8.4\n      laravel: 13.*\n");
}

/**
 * @return array{int, string}
 */
function supportContractRun(string $root): array
{
    $command = implode(' ', [
        'CAPELL_SUPPORT_CONTRACT_ROOT=' . escapeshellarg($root),
        escapeshellarg(PHP_BINARY),
        escapeshellarg(dirname(__DIR__, 2) . '/scripts/check-support-contract.php'),
        '2>&1',
    ]);

    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

function supportContractDeleteDirectory(string $path): void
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
