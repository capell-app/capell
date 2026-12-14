<?php

declare(strict_types=1);

use Capell\Tests\Support\CommandFixture;

/**
 * Stands in for scripts/testing/with-release-lock.py and runs what the harness hands it, so the docker
 * call the fixture records is the one the real gate would start. It accepts both of the gate's forms:
 * "[-B] with-release-lock.py -- <command>" and "[-B] with-release-lock.py --compose <compose> -- <exec arguments>",
 * which the real script turns into "<compose> exec <exec arguments>".
 */
function harnessReleaseLockStandIn(): string
{
    return <<<'BASH'
        #!/usr/bin/env bash
        if [ "$1" = -B ]; then shift; fi
        shift
        if [ "$1" = --compose ]; then
            shift
            compose=()
            while [ "$#" -gt 0 ] && [ "$1" != -- ]; do compose+=("$1"); shift; done
            shift
            exec "${compose[@]}" exec "$@"
        fi
        if [ "$1" = -- ]; then shift; fi
        exec "$@"

        BASH;
}

it('forwards quality commands and arguments through the harness as the application user', function (string $shortcut, array $command): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('capell');
    $fixture->files->copy('scripts/testing/release-lock-bridge.sh');
    $fixture->files->write('vendor/bin/pest', '#!/usr/bin/env bash');
    chmod($fixture->files->root . '/vendor/bin/pest', 0755);
    $fixture->files->write('bin/python3', harnessReleaseLockStandIn());
    chmod($fixture->files->root . '/bin/python3', 0755);
    try {
        $process = $fixture->run(['bash', 'capell', $shortcut, '--example=value with spaces'], [
            'CAPELL_SCREENSHOT_RUNNER_HOST_PATH' => '',
            'CAPELL_SCREENSHOT_RUNNER_PATH' => '',
        ]);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $calls = $fixture->calls('docker');
        $call = array_pop($calls);
        throw_unless(is_array($call), RuntimeException::class, 'The harness must dispatch the quality command.');
        $arguments = $call['arguments'];
        expect(array_slice($arguments, -count($command) - 1))->toBe([...$command, '--example=value with spaces'])
            ->and($arguments)->toContain('--user', 'capell');
    } finally {
        $fixture->close();
    }
})->with([
    'formatter' => ['pint', ['vendor/bin/pint']],
    'analysis' => ['analyze', ['composer', 'analyze']],
    'preflight' => ['preflight', ['composer', 'preflight']],
]);

it('runs the preflight stages in the testing environment like the other test commands', function (string $shortcut): void {
    $fixture = new CommandFixture;
    $fixture->files->copy('capell');
    $fixture->files->copy('scripts/testing/release-lock-bridge.sh');
    $fixture->files->write('vendor/bin/pest', '#!/usr/bin/env bash');
    chmod($fixture->files->root . '/vendor/bin/pest', 0755);
    $fixture->files->write('bin/python3', harnessReleaseLockStandIn());
    chmod($fixture->files->root . '/bin/python3', 0755);
    try {
        $process = $fixture->run(['bash', 'capell', $shortcut], [
            'CAPELL_SCREENSHOT_RUNNER_HOST_PATH' => '',
            'CAPELL_SCREENSHOT_RUNNER_PATH' => '',
        ]);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $calls = $fixture->calls('docker');
        $call = array_pop($calls);
        throw_unless(is_array($call), RuntimeException::class, 'The harness must dispatch the quality command.');
        expect($call['arguments'])->toContain('APP_ENV=testing', 'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:');
    } finally {
        $fixture->close();
    }
})->with(['preflight', 'preflight-all']);
