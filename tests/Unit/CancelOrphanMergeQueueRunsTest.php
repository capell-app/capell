<?php

declare(strict_types=1);

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('cancels merge-queue runs whose group left the queue and keeps the live group and its own run', function (): void {
    if (PHP_OS_FAMILY === 'Windows' || (new ExecutableFinder)->find('bash') === null) {
        test()->markTestSkipped('The merge-queue cleanup script needs Bash.');
    }

    $root = dirname(__DIR__, 2);
    $process = new Process(['bash', $root . '/tests/Shell/cancel-orphan-merge-queue-runs.sh'], $root);
    // Hang ceiling only.
    $process->setTimeout(120);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getOutput())->toContain('PASS: dead and stale groups are cancelled')
        ->and($process->getOutput())->toContain('PASS: nothing is cancelled when the merge queue cannot be read')
        ->and($process->getOutput())->toContain('PASS: nothing is cancelled when the merge queue is longer than one page');
});

it('runs the orphan cleanup as its own merge-group job that can cancel runs', function (): void {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/merge-queue-test-all.yml');

    expect($workflow)->toMatch('/\n  cancel-orphans:\n(?:    .*\n|\n)*?    if: \$\{\{ github\.event_name == \'merge_group\' \}\}\n/')
        ->and($workflow)->toMatch('/\n  cancel-orphans:\n(?:    .*\n|\n)*?      actions: write\n/')
        ->and($workflow)->toContain('run: bash scripts/cancel-orphan-merge-queue-runs.sh');
});
