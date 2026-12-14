<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('refuses a test run whose path argument holds several paths or does not exist, before anything is dispatched', function (): void {
    if (PHP_OS_FAMILY === 'Windows' || (new ExecutableFinder)->find('bash') === null) {
        test()->markTestSkipped('The test dispatch guard needs Bash.');
    }

    $root = dirname(__DIR__, 2);
    $process = new Process(['bash', $root . '/tests/Shell/capell-refuses-unusable-test-paths.sh'], $root);
    // Hang ceiling only.
    $process->setTimeout(300);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getOutput())->toContain('capell-refuses-unusable-test-paths: ok');
});
