<?php

declare(strict_types=1);

use Capell\Tests\Support\CommandFixture;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

it('verifies the live documented Capell command examples', function (): void {
    $root = dirname(__DIR__, 2);
    $process = new Process([PHP_BINARY, 'scripts/check-docs-artisan-commands.php'], $root);
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);

    $process->mustRun();

    expect($process->getOutput())
        ->toContain('documented Capell command examples agree with the registered command definitions.');
});

it('discovers fenced Capell commands across the documentation tree by default', function (): void {
    $root = documentationArtisanCommandsFixture('# Root');
    mkdir($root . '/docs/nested', 0777, true);
    file_put_contents($root . '/docs/nested/commands.md', <<<'MARKDOWN'
        ```bash
        php artisan capell:not-a-command
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root, discoverPaths: true);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('docs/nested/commands.md:2')
            ->and($output)->toContain('unknown documented command [capell:not-a-command]');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('dispatches the documented command gate from full preflight and CI after dependency installation', function (): void {
    $root = dirname(__DIR__, 2);
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/run-preflight.php');
    $fixture->files->copy('scripts/heavy-admission.php');
    try {
        $process = $fixture->run([PHP_BINARY, 'scripts/run-preflight.php', '--all', 'docs-commands'], [
            'COMPOSER_BINARY' => $fixture->files->root . '/bin/composer',
        ]);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(array_column($fixture->calls('composer'), 'arguments'))->toBe([['check:docs-commands']]);

        /** @var array{jobs: array<string, array{steps: list<array{name?: string, run?: string}>}>} $workflow */
        $workflow = Yaml::parseFile($root . '/.github/workflows/code-quality-and-styling.yml');
        $steps = $workflow['jobs']['quality']['steps'];
        $installed = false;
        $checked = false;
        foreach ($steps as $step) {
            if (($step['name'] ?? '') === 'Install Composer dependencies') {
                $installed = true;
            }

            if (($step['name'] ?? '') === 'Check documented Artisan commands') {
                expect($installed)->toBeTrue('The registered commands need their installed dependencies.');
                file_put_contents($fixture->files->root . '/commands.jsonl', '');
                $check = $fixture->run(['bash', '-c', $step['run'] ?? '']);
                expect($check->getExitCode())->toBe(0)
                    ->and(array_column($fixture->calls('composer'), 'arguments'))->toBe([['run', 'check:docs-commands']]);
                $checked = true;
            }
        }

        expect($checked)->toBeTrue();
    } finally {
        $fixture->close();
    }
});

it('accepts registered commands and complete non-interactive first-user options', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        # Install

        ```bash
        php artisan capell:install \
          --no-interaction \
          --url=https://example.test \
          --package-mode=all \
          --theme=default \
          --name="Admin User" \
          --email=admin@example.test \
          --password=local-password \
          --clear-cache \
          --install-welcome-route
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('1 documented Capell command example agrees with the registered command definitions.');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('rejects an unregistered documented command', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:not-a-command
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('unknown documented command [capell:not-a-command]');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('rejects an option that is absent from the registered command definition', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:doctor --json --invented
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('unknown option [--invented] for [capell:doctor]');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('accepts aliases exposed by a registered command definition', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:doctor:legacy --json
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('1 documented Capell command example agrees with the registered command definitions.');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('ignores wrapper options before the Artisan invocation', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        docker compose --env-file .env run --rm app php artisan capell:doctor --json
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('1 documented Capell command example agrees with the registered command definitions.');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('allows explicitly marked companion-package command fences', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        <!-- capell-docs-commands: optional-package -->
        ```bash
        composer require capell-app/example
        php artisan capell:example-install --package-option
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('0 documented Capell command examples agree')
            ->and($output)->toContain('1 optional-package example was not checked');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('rejects optional-package markers on registered Foundation commands', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        <!-- capell-docs-commands: optional-package -->
        ```bash
        php artisan capell:doctor --json
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('capell:doctor is registered by Foundation')
            ->and($output)->toContain('remove the optional-package marker');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('requires first-user options as a complete set', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:install --no-interaction --name="Admin User" --email=admin@example.test
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('first-user install must pass --name, --email, and --password together')
            ->and($output)->toContain('missing --password');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('accepts --email alone, which the install answers with a generated password and a sign-in link', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:install --packages=capell-app/blog --email=you@example.com --no-interaction
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($output)->not->toContain('first-user install must pass')
            ->and($exitCode)->toBe(0);
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('requires every prompt decision on a non-interactive first-user install', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:install \
          --no-interaction \
          --url=https://example.test \
          --name="Admin User" \
          --email=admin@example.test \
          --password=local-password
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('non-interactive first-user install is missing explicit prompt options')
            ->and($output)->toContain('--package-mode or --packages or --all-packages')
            ->and($output)->toContain('--theme')
            ->and($output)->toContain('--clear-cache')
            ->and($output)->toContain('--install-welcome-route');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('keeps existing-user selection separate from account creation', function (): void {
    $root = documentationArtisanCommandsFixture(<<<'MARKDOWN'
        ```bash
        php artisan capell:install \
          --no-interaction \
          --user=existing@example.test \
          --name="Replacement User" \
          --email=replacement@example.test \
          --password=local-password
        ```
        MARKDOWN);

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(2)
            ->and($output)->toContain('--user selects an existing default author')
            ->and($output)->toContain('cannot be combined with --name, --email, or --password');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

it('ignores inline commands because only copyable fenced examples are executable', function (): void {
    $root = documentationArtisanCommandsFixture(
        'Run `php artisan capell:not-a-command --invented` only after reading the package guide.',
    );

    try {
        [$exitCode, $output] = runDocumentationArtisanCommandsCheck($root);

        expect($exitCode)->toBe(0)
            ->and($output)->toContain('0 documented Capell command examples agree with the registered command definitions.');
    } finally {
        deleteDocumentationArtisanCommandsFixture($root);
    }
});

function documentationArtisanCommandsFixture(string $markdown): string
{
    $root = sys_get_temp_dir() . '/capell-docs-artisan-commands-' . bin2hex(random_bytes(8));
    mkdir($root, 0777, true);

    file_put_contents($root . '/README.md', $markdown . "\n");
    file_put_contents($root . '/command-registry.json', json_encode([
        'commands' => [
            documentationArtisanCommandDefinition('capell:install', [
                'demo',
                'fresh',
                'package-mode',
                'packages',
                'all-packages',
                'theme',
                'url',
                'user',
                'name',
                'email',
                'password',
                'clear-cache',
                'install-welcome-route',
                'production',
                'no-interaction',
            ]),
            documentationArtisanCommandDefinition(
                'capell:doctor',
                ['json', 'no-interaction'],
                ['capell:doctor:legacy'],
            ),
        ],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    return $root;
}

/**
 * @param  list<string>  $options
 * @param  list<string>  $aliases
 * @return array{name: string, usage: list<string>, definition: array{options: array<string, array{name: string}>}}
 */
function documentationArtisanCommandDefinition(string $name, array $options, array $aliases = []): array
{
    $definitions = [];

    foreach ($options as $option) {
        $definitions[$option] = ['name' => '--' . $option];
    }

    return [
        'name' => $name,
        'usage' => [$name . ' [options]', ...$aliases],
        'definition' => ['options' => $definitions],
    ];
}

/**
 * @return array{int, string}
 */
function runDocumentationArtisanCommandsCheck(string $root, bool $discoverPaths = false): array
{
    $environment = [
        'CAPELL_DOCS_COMMANDS_ROOT' => $root,
        'CAPELL_DOCS_COMMANDS_REGISTRY' => $root . '/command-registry.json',
    ];

    if (! $discoverPaths) {
        $environment['CAPELL_DOCS_COMMANDS_PATHS'] = 'README.md';
    }

    $process = new Process(
        [PHP_BINARY, dirname(__DIR__, 2) . '/scripts/check-docs-artisan-commands.php'],
        $root,
        $environment,
    );
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);
    $process->run();

    return [$process->getExitCode() ?? 1, $process->getOutput() . $process->getErrorOutput()];
}

function deleteDocumentationArtisanCommandsFixture(string $path): void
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

it('refuses to run tests against a Testbench skeleton that workbench preparation rewrote', function (): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/run-preflight.php');
    $fixture->files->copy('scripts/heavy-admission.php');

    $marker = $fixture->files->root . '/vendor/orchestra/testbench-core/laravel/.capell-workbench-prepared';
    mkdir(dirname($marker), 0777, true);
    file_put_contents($marker, '');

    try {
        $process = $fixture->run([PHP_BINARY, 'scripts/run-preflight.php', 'tests'], [
            'COMPOSER_BINARY' => $fixture->files->root . '/bin/composer',
        ]);

        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain('composer reinstall orchestra/testbench-core')
            ->and($fixture->calls('composer'))->toBe([]);

        unlink($marker);
        $clean = $fixture->run([PHP_BINARY, 'scripts/run-preflight.php', 'tests'], [
            'COMPOSER_BINARY' => $fixture->files->root . '/bin/composer',
        ]);

        expect($clean->getExitCode())->toBe(0, $clean->getErrorOutput())
            ->and(array_column($fixture->calls('composer'), 'arguments'))->toBe([['test:preflight']]);
    } finally {
        $fixture->close();
    }
});

it('publishes the prebuilt frontend assets into a skeleton that lacks them before running tests', function (): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/run-preflight.php');
    $fixture->files->copy('scripts/heavy-admission.php');

    $manifest = $fixture->files->root . '/vendor/orchestra/testbench-core/laravel/public/vendor/capell-frontend/manifest.json';
    $fixture->fake('testbench', <<<'PHP'
        $manifest = getcwd() . '/vendor/orchestra/testbench-core/laravel/public/vendor/capell-frontend/manifest.json';
        mkdir(dirname($manifest), 0777, true);
        file_put_contents($manifest, '{}');
        PHP);
    $fixture->files->write('vendor/bin/testbench', file_get_contents($fixture->files->root . '/bin/testbench') ?: '');
    chmod($fixture->files->root . '/vendor/bin/testbench', 0755);

    try {
        $process = $fixture->run([PHP_BINARY, 'scripts/run-preflight.php', 'tests'], [
            'COMPOSER_BINARY' => $fixture->files->root . '/bin/composer',
        ]);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($manifest)->toBeFile()
            ->and(array_column($fixture->calls('testbench'), 'arguments'))->toBe([['vendor:publish', '--tag=capell-frontend-assets', '--force']])
            ->and(array_column($fixture->calls('composer'), 'arguments'))->toBe([['test:preflight']]);
    } finally {
        $fixture->close();
    }
});

it('stops before the tests when the frontend assets cannot be published and names the directory and command', function (): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/run-preflight.php');
    $fixture->files->copy('scripts/heavy-admission.php');
    $fixture->fake('testbench');
    $fixture->files->write('vendor/bin/testbench', file_get_contents($fixture->files->root . '/bin/testbench') ?: '');
    chmod($fixture->files->root . '/vendor/bin/testbench', 0755);

    try {
        $process = $fixture->run([PHP_BINARY, 'scripts/run-preflight.php', 'tests'], [
            'COMPOSER_BINARY' => $fixture->files->root . '/bin/composer',
        ]);

        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain('public/vendor/capell-frontend')
            ->and($process->getErrorOutput())->toContain('vendor:publish --tag=capell-frontend-assets --force')
            ->and($fixture->calls('composer'))->toBe([]);
    } finally {
        $fixture->close();
    }
});
