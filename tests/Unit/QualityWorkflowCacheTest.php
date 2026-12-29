<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

/** @return list<array<string, mixed>> */
function qualityWorkflowSteps(): array
{
    return Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml')['jobs']['quality']['steps'];
}

/** @param  array<string, mixed>  $step */
function qualityStepRunsOn(array $step, string $event): bool
{
    return new WorkflowConditionEvaluator(['github.event_name' => $event])->evaluate($step['if'] ?? 'true');
}

it('restores the Rector cache, runs Rector and refuses what it would change', function (string $event, string $command): void {
    $steps = qualityWorkflowSteps();
    $caches = array_filter($steps, static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/cache@') && str_contains($step['with']['path'], 'var/rector'));
    $rector = array_filter($steps, static fn (array $step): bool => in_array($step['run'] ?? '', ['scripts/rector-changed.sh', 'composer rector'], true) && qualityStepRunsOn($step, $event));

    expect($caches)->toHaveCount(1)
        ->and(array_column($rector, 'run'))->toBe([$command]);

    $cache = collect($caches)->sole();
    $verdicts = array_filter($steps, static fn (array $step, int $index): bool => $index > array_key_first($rector) && ($step['run'] ?? '') === 'git diff --exit-code', ARRAY_FILTER_USE_BOTH);

    expect(array_key_first($caches))->toBeLessThan(array_key_first($rector))
        ->and($cache)->not->toHaveKey('if')
        ->and($cache['with']['key'])->toContain("'composer.lock'", "'rector.php'")
        ->and($cache['with']['restore-keys'])->not->toBeEmpty()
        ->and($verdicts)->not->toBeEmpty()
        ->and(array_column([...$rector, ...$verdicts], 'continue-on-error'))->toBe([])
        ->and(array_column($verdicts, 'if'))->toBe([]);
})->with([
    'a pull request' => ['pull_request', 'scripts/rector-changed.sh'],
    'the merge queue' => ['merge_group', 'composer rector'],
    'main' => ['push', 'composer rector'],
]);

it('checks the code style of every pull request and merge group', function (string $event): void {
    $pint = array_values(array_filter(qualityWorkflowSteps(), static fn (array $step): bool => ($step['run'] ?? '') === 'composer cs:check'));

    expect($pint)->toHaveCount(1)
        ->and(qualityStepRunsOn($pint[0], $event))->toBeTrue()
        ->and($pint[0])->not->toHaveKey('continue-on-error');
})->with(['pull_request', 'merge_group']);

it('keeps each PHPStan configuration in its own cached result cache directory', function (): void {
    $root = dirname(__DIR__, 2);
    $cached = implode("\n", array_column(array_column(qualityWorkflowSteps(), 'with'), 'path'));
    $tmpDir = static fn (string $config): ?string => preg_match('/^\s*tmpDir:\s*(\S+)/m', (string) file_get_contents($root . '/' . $config), $match) === 1 ? $match[1] : null;

    $directories = array_map(static fn (string $config): string => str_replace('%currentWorkingDirectory%/', '', (string) $tmpDir($config)), ['phpstan.neon', 'phpstan/deprecations.neon']);

    expect($directories[0])->not->toBe($directories[1])
        ->and(explode("\n", $cached))->toContain(...$directories);
});

it('saves the quality caches on main so every pull request can restore them', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');

    expect($workflow['on']['push']['branches'])->toBe(['main'])
        ->and($workflow['on'])->toHaveKeys(['pull_request', 'merge_group']);
});

it('runs the advisory PHPStan deprecation pass only on main pushes', function (): void {
    $passes = array_values(array_filter(qualityWorkflowSteps(), static fn (array $step): bool => ($step['run'] ?? '') === 'composer phpstan:deprecations'));

    expect($passes)->toHaveCount(1)
        ->and(qualityStepRunsOn($passes[0], 'push'))->toBeTrue()
        ->and(qualityStepRunsOn($passes[0], 'pull_request'))->toBeFalse()
        ->and(qualityStepRunsOn($passes[0], 'merge_group'))->toBeFalse()
        ->and($passes[0]['continue-on-error'])->toBeTrue();
});
