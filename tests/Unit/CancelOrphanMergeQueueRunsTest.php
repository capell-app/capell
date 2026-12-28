<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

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
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/merge-queue-test-all.yml');
    $jobs = array_filter($workflow['jobs'], static fn (array $job): bool => array_any(
        $job['steps'] ?? [],
        static fn (array $step): bool => str_contains($step['run'] ?? '', 'scripts/cancel-orphan-merge-queue-runs.sh'),
    ));

    expect($jobs)->toHaveCount(1);
    $job = reset($jobs);

    expect($job['permissions']['actions'])->toBe('write')
        ->and(new WorkflowConditionEvaluator(['github.event_name' => 'merge_group'])->evaluate($job['if']))->toBeTrue()
        ->and(new WorkflowConditionEvaluator(['github.event_name' => 'pull_request'])->evaluate($job['if']))->toBeFalse();
});
