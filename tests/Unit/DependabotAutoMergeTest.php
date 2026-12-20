<?php

declare(strict_types=1);

use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

// On 2026-12-20 four Dependabot groups had each changed the root composer.lock, so
// merging the Filament update left every one of them in conflict. One group per lock
// leaves no sibling to conflict, and minor and patch updates merge themselves.

it('gives each lock one minor and patch group that Dependabot rebases itself', function (): void {
    /** @var array{updates: list<array<string, mixed>>} $dependabot */
    $dependabot = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/dependabot.yml');
    $seen = [];

    foreach ($dependabot['updates'] as $update) {
        $directories = $update['directories'] ?? [$update['directory']];
        foreach ($directories as $directory) {
            $key = $update['package-ecosystem'] . ' ' . $directory;
            expect($seen)->not->toContain($key);
            $seen[] = $key;
        }

        expect($update['rebase-strategy'] ?? null)->toBe('auto', $update['package-ecosystem'])
            ->and($update['groups'])->toHaveCount(1);

        $group = array_values($update['groups'])[0];
        expect($group['update-types'])->toBe(['minor', 'patch'])
            ->and($group['patterns'])->toBe(['*']);
    }

    expect($seen)->toContain('composer /', 'npm /', 'npm /packages/admin', 'npm /packages/frontend', 'github-actions /');
});

it('holds the frontend on an Alpine release that still runs on the Safari 14 baseline', function (): void {
    /** @var array{updates: list<array<string, mixed>>} $dependabot */
    $dependabot = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/dependabot.yml');
    $frontend = array_values(array_filter(
        $dependabot['updates'],
        static fn (array $update): bool => $update['package-ecosystem'] === 'npm' && ($update['directory'] ?? null) === '/packages/frontend',
    ))[0];
    /** @var array{version: string} $package */
    $package = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/packages/frontend/package-lock.json'), true, 512, JSON_THROW_ON_ERROR)['packages']['node_modules/alpinejs'];

    expect($frontend['ignore'])->toContain(['dependency-name' => 'alpinejs', 'versions' => ['>= 3.16.2']])
        ->and(version_compare($package['version'], '3.16.2', '<'))->toBeTrue();
});

it('labels only minor and patch Dependabot updates and runs no pull request code', function (): void {
    $root = dirname(__DIR__, 2);
    $workflow = Yaml::parseFile($root . '/.github/workflows/dependabot-auto-merge.yml');
    $job = $workflow['jobs']['label'];
    $steps = array_column($job['steps'], null, 'name');
    $label = $steps['Label it ready to merge'];
    $runs = static fn (string $condition, array $values): bool => new WorkflowConditionEvaluator($values)->evaluate($condition);

    expect(array_keys($workflow['on']))->toBe(['pull_request'])
        ->and($job['permissions'])->toBe(['contents' => 'read', 'pull-requests' => 'write'])
        ->and(implode("\n", array_map(static fn (array $step): string => $step['uses'] ?? '', $job['steps'])))->not->toContain('actions/checkout')
        ->and($label['run'])->toContain('labels[]=ready-to-merge');

    foreach (['minor' => true, 'patch' => true, 'major' => false, '' => false] as $type => $labelled) {
        $value = $type === '' ? '' : 'version-update:semver-' . $type;
        expect($runs($label['if'], ['steps.metadata.outputs.update-type' => $value]))->toBe($labelled, $type);
    }

    foreach ([['dependabot[bot]', 'dependabot[bot]', true], ['dependabot[bot]', 'howdu', false], ['howdu', 'howdu', false]] as [$author, $actor, $expected]) {
        expect($runs($job['if'], ['github.event.pull_request.user.login' => $author, 'github.actor' => $actor]))->toBe($expected);
    }
});
