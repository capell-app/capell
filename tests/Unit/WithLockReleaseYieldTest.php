<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('ends a shared holder of the release gate when a release is waiting for it', function (string $script, string $marker): void {
    $finder = new ExecutableFinder;

    if (PHP_OS_FAMILY === 'Windows' || $finder->find('bash') === null) {
        test()->markTestSkipped('The release gate fixture requires Unix and Bash.');
    }

    $root = dirname(__DIR__, 2);
    $process = new Process(['bash', $root . '/tests/Shell/' . $script], $root);
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getOutput())->toContain($marker);
})->with([
    'host command' => ['with-lock-release-yield.sh', 'with-lock-release-yield: ok'],
    'container command' => ['with-release-lock-compose-yield.sh', 'with-release-lock-compose-yield: ok'],
]);
