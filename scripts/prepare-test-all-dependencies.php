<?php

declare(strict_types=1);

require_once __DIR__ . '/test-all/ProcessRunner.php';

// Pull requests and the merge queue install composer.lock, so an upstream release can
// only change what they test through its own lock-update pull request. The nightly run
// passes --dependencies=latest to learn early when a new release breaks the suite.
$parsedOptions = getopt('', ['laravel:', 'testbench:', 'dependencies:']);
$options = is_array($parsedOptions) ? $parsedOptions : [];
$laravel = $options['laravel'] ?? null;
$testbench = $options['testbench'] ?? null;
$dependencies = $options['dependencies'] ?? 'locked';
$supported = [
    '13.*' => '11.*',
];

if (! is_string($laravel) || ! is_string($testbench) || ($supported[$laravel] ?? null) !== $testbench
    || ! in_array($dependencies, ['locked', 'latest'], true)) {
    fwrite(STDERR, 'Usage: php scripts/prepare-test-all-dependencies.php --laravel=13.* --testbench=11.* [--dependencies=locked|latest]' . PHP_EOL);

    exit(2);
}

$root = dirname(__DIR__);

if ($dependencies === 'locked') {
    $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $locked = [];
    foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
        $locked[$package['name']] = ltrim((string) $package['version'], 'v');
    }

    foreach (['laravel/framework' => $laravel, 'orchestra/testbench' => $testbench] as $name => $constraint) {
        $major = rtrim($constraint, '.*');
        if (! str_starts_with(($locked[$name] ?? '') . '.', $major . '.')) {
            fwrite(STDERR, sprintf(
                'composer.lock pins %s %s, which is not %s. Update the lock, or pass --dependencies=latest.' . PHP_EOL,
                $name,
                $locked[$name] ?? '(missing)',
                $constraint,
            ));

            exit(2);
        }
    }

    $commands = [
        ['php', 'scripts/check-composer-local-paths.php'],
        ['composer', 'run', 'check:composer-lock'],
        ['composer', 'install', '--no-interaction', '--no-progress', '--ansi', '--optimize-autoloader'],
    ];
} else {
    $commands = [
        ['php', 'scripts/check-composer-local-paths.php'],
        ['composer', 'run', 'check:composer-lock'],
        ['composer', 'remove', '--no-interaction', '--no-progress', '--ansi', '--dev', '--no-update', 'laravel/pao'],
        ['composer', 'require', '--no-interaction', '--no-progress', '--ansi', '--no-update', 'laravel/framework:' . $laravel],
        ['composer', 'require', '--no-interaction', '--no-progress', '--ansi', '--dev', '--no-update', 'orchestra/testbench:' . $testbench],
        [
            'composer',
            'update',
            '--no-interaction',
            '--no-progress',
            '--ansi',
            '--optimize-autoloader',
            '--with-all-dependencies',
            '-W',
        ],
    ];
}

foreach ($commands as $command) {
    $exitCode = ProcessRunner::run($command, $root);

    if ($exitCode !== 0) {
        exit($exitCode);
    }
}
