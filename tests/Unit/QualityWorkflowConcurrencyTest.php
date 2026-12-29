<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

it('cancels superseded quality runs but never a required merge-group run', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');
    $cancel = $workflow['concurrency']['cancel-in-progress'];
    $cancels = static fn (string $event): bool => is_bool($cancel)
        ? $cancel
        : new WorkflowConditionEvaluator(['github.event_name' => $event])->evaluate($cancel);

    // Each branch has its own group, so one pull request never cancels another.
    expect($workflow['concurrency']['group'])->toContain('${{ github.ref }}')
        ->and($cancels('pull_request'))->toBeTrue()
        ->and($cancels('merge_group'))->toBeFalse();
});
