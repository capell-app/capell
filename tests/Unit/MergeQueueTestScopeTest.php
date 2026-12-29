<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

it('skips the merge queue matrix only for changes Test All does not cover', function (): void {
    $root = dirname(__DIR__, 2);
    $testAll = Yaml::parseFile($root . '/.github/workflows/test-full.yml');
    $scopePaths = file($root . '/.github/ci/test-all-paths.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    expect($scopePaths)->toContain(...$testAll['on']['pull_request']['paths'])
        ->toContain('.github/workflows/merge-queue-test-all.yml', '.github/ci/test-all-paths.txt');
});

it('runs the merge queue matrix whenever its scope cannot be decided', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/merge-queue-test-all.yml');
    $matrix = $workflow['jobs']['full-matrix'];
    // Without !cancelled() GitHub skips a job whose needed job failed, whatever the rest of its condition says.
    expect((array) $matrix['needs'])->toContain('scope')
        ->and($matrix['if'])->toContain('!cancelled()');

    $gate = array_values(array_filter(array_column($workflow['jobs']['gate']['steps'], 'env'), static fn (array $env): bool => isset($env['MATRIX_REQUIRED'])));
    expect($gate)->toHaveCount(1);

    foreach ([$matrix['if'], $gate[0]['MATRIX_REQUIRED']] as $condition) {
        $runs = static fn (string $result, string $relevant, string $event = 'merge_group'): bool => new WorkflowConditionEvaluator([
            'github.event_name' => $event,
            'needs.scope.result' => $result,
            'needs.scope.outputs.relevant' => $relevant,
        ])->evaluate(str_replace('!cancelled()', 'true', $condition));

        expect($runs('failure', ''))->toBeTrue()
            ->and($runs('success', 'true'))->toBeTrue()
            ->and($runs('success', 'false'))->toBeFalse()
            ->and($runs('failure', '', 'pull_request'))->toBeFalse();
    }
});
