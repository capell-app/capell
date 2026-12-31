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

it('lets Dependabot read every npm manifest it updates', function (): void {
    $root = dirname(__DIR__, 2);
    $updates = array_filter(Yaml::parseFile($root . '/.github/dependabot.yml')['updates'], static fn (array $update): bool => $update['package-ecosystem'] === 'npm');

    expect($updates)->not->toBeEmpty();

    foreach ($updates as $update) {
        $manifest = json_decode((string) file_get_contents($root . rtrim((string) $update['directory'], '/') . '/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $outside = array_keys(array_filter(
            [...$manifest['dependencies'] ?? [], ...$manifest['devDependencies'] ?? []],
            static fn (string $version): bool => str_starts_with($version, 'file:../'),
        ));

        // One folder outside the repository that is not on the ignore list stops all npm updates of the directory.
        expect(array_diff($outside, array_column($update['ignore'] ?? [], 'dependency-name')))->toBe([], $update['directory']);
    }
});

it('leaves room for a security release of the selector parser that a stylesheet plugin pins', function (string $package): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/packages/' . $package . '/package.json'), true, flags: JSON_THROW_ON_ERROR);

    // An exact version here cannot be lifted by a security update.
    expect($manifest['overrides']['@tailwindcss/typography']['postcss-selector-parser'])->toStartWith('^');
})->with(['admin', 'frontend']);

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

    foreach ([['dependabot[bot]', 'dependabot[bot]', true], ['dependabot[bot]', 'octocat', false], ['octocat', 'octocat', false]] as [$author, $actor, $expected]) {
        expect($runs($job['if'], ['github.event.pull_request.user.login' => $author, 'github.actor' => $actor]))->toBe($expected);
    }
});

it('moves every Filament package in the root composer group, with no separate updater', function (): void {
    $root = dirname(__DIR__, 2);
    /** @var array{updates: list<array<string, mixed>>} $dependabot */
    $dependabot = Yaml::parseFile($root . '/.github/dependabot.yml');
    $composer = array_values(array_filter($dependabot['updates'], static fn (array $update): bool => $update['package-ecosystem'] === 'composer' && ($update['directory'] ?? null) === '/'))[0];

    // Filament's packages require each other at exact versions, so they update together or not at all.
    expect(array_column($composer['ignore'] ?? [], 'dependency-name'))->not->toContain('filament/*')
        ->and(array_column($composer['ignore'] ?? [], 'dependency-name'))->not->toContain('filament/filament')
        ->and(array_values($composer['groups'])[0]['patterns'])->toBe(['*'])
        ->and($root . '/.github/workflows/dependency-update-pr.yml')->not->toBeFile()
        ->and($root . '/scripts/propose-dependency-update.php')->not->toBeFile();

    foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $workflow) {
        expect(file_get_contents($workflow))->not->toContain('propose-dependency-update');
    }
});
