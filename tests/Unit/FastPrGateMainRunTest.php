<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

// merge-pr --urgent compares a pull request's failed Fast PR gate shard with a completed run of the same
// Test All job on main's last five first-parent commits. Test All had no push trigger, so main had no such
// run and every main-side failure blocked every pull request (#1817, #1830, #1832, #1835 on 2026-12-11).

/**
 * @return array<string, mixed>
 */
function fastPrGateWorkflow(): array
{
    return Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/test-full.yml');
}

function fastPrGateJobRuns(string $job, string $event, string $ref): bool
{
    return new WorkflowConditionEvaluator([
        'github.actor' => 'howdu',
        'github.event_name' => $event,
        'github.ref' => $ref,
        'github.event.pull_request.draft' => false,
    ])->evaluate((string) fastPrGateWorkflow()['jobs'][$job]['if']);
}

it('runs Test All on every push to main, whatever the commit changes', function (): void {
    $push = fastPrGateWorkflow()['on']['push'] ?? null;

    expect($push)->toBe(['branches' => ['main']]);
});

it('runs only the Fast PR gate on a push to main', function (): void {
    expect(fastPrGateJobRuns('fast-pr', 'push', 'refs/heads/main'))->toBeTrue()
        ->and(fastPrGateJobRuns('fast-pr', 'push', 'refs/heads/feature'))->toBeFalse()
        ->and(fastPrGateJobRuns('fast-pr', 'pull_request', 'refs/pull/1/merge'))->toBeTrue()
        ->and(fastPrGateJobRuns('matrix', 'push', 'refs/heads/main'))->toBeFalse()
        ->and(fastPrGateJobRuns('matrix', 'pull_request', 'refs/pull/1/merge'))->toBeTrue()
        ->and(fastPrGateWorkflow()['jobs']['fast-pr']['name'])->toBe('Fast PR gate');
});

it('lets a newer push to main cancel the older run in a group of its own', function (): void {
    $concurrency = fastPrGateWorkflow()['concurrency'];

    // The group must differ from the Test All group nightly main uses on the same ref, or a push would cancel it.
    expect($concurrency['cancel-in-progress'])->toBeTrue()
        ->and($concurrency['group'])->toContain("github.event_name == 'push' && format('{0}-fast-pr-main', github.ref)")
        ->and($concurrency['group'])->toContain("format('{0}-phpunit-full', github.head_ref || github.ref)");
});
