<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

it('restores the Rector cache before running transformations', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');
    $steps = $workflow['jobs']['quality']['steps'];
    $names = array_column($steps, 'name');
    $cacheIndex = array_search('Cache Rector result cache', $names, true);
    $checkIndex = array_search('Apply Rector transformations', $names, true);
    $changedIndex = array_search('Apply Rector transformations on changed files', $names, true);

    expect($cacheIndex)->not->toBeFalse()
        ->and($checkIndex)->not->toBeFalse()
        ->and($changedIndex)->not->toBeFalse();

    $cache = $steps[$cacheIndex];
    $phpstan = $steps[array_search('Cache PHPStan result cache', $names, true)];
    $prefix = 'rector-${{ runner.os }}-';
    $hash = "\${{ hashFiles('composer.lock', 'rector.php', 'packages/*/rector.php') }}";

    expect($cacheIndex)->toBeLessThan($checkIndex)
        ->and($cacheIndex)->toBeLessThan($changedIndex)
        ->and($cache['uses'])->toBe($phpstan['uses'])
        ->and($cache['with']['path'])->toBe('var/rector')
        ->and($cache['with']['key'])->toBe($prefix . $hash . '-${{ github.sha }}')
        ->and(explode("\n", trim($cache['with']['restore-keys'])))->toBe([
            $prefix . $hash . '-',
            $prefix,
        ])
        ->and($cache)->not->toHaveKey('if')
        ->and($steps[$changedIndex]['if'])->toBe("github.event_name == 'pull_request'")
        ->and($steps[$changedIndex]['run'])->toBe('scripts/rector-changed.sh')
        ->and($steps[$checkIndex]['if'])->toBe("github.event_name != 'pull_request'")
        ->and($steps[$changedIndex])->not->toHaveKey('continue-on-error')
        ->and($steps[$checkIndex])->not->toHaveKey('continue-on-error');
});

it('retains the full quality commands and Rector change detection', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');
    $steps = $workflow['jobs']['quality']['steps'];
    $names = array_column($steps, 'name');
    $rectorIndex = array_search('Apply Rector transformations', $names, true);
    $pintIndex = array_search('Run Pint check', $names, true);

    expect($steps[$rectorIndex]['run'])->toBe('composer rector:all')
        ->and($steps[$rectorIndex + 1])->toBe([
            'name' => 'Verify Rector left no uncommitted changes',
            'run' => 'git diff --exit-code',
        ])
        ->and($steps[$pintIndex]['run'])->toBe('composer cs:check');
});

it('keeps each PHPStan configuration in its own cached result cache directory', function (): void {
    $root = dirname(__DIR__, 2);
    $workflow = Yaml::parseFile($root . '/.github/workflows/code-quality-and-styling.yml');
    $steps = $workflow['jobs']['quality']['steps'];
    $cache = $steps[array_search('Cache PHPStan result cache', array_column($steps, 'name'), true)];
    $tmpDir = static fn (string $config): ?string => preg_match('/^\s*tmpDir:\s*(\S+)/m', (string) file_get_contents($root . '/' . $config), $match) === 1 ? $match[1] : null;

    expect($tmpDir('phpstan.neon'))->toBe('%currentWorkingDirectory%/var/phpstan/full')
        ->and($tmpDir('phpstan/deprecations.neon'))->toBe('%currentWorkingDirectory%/var/phpstan/deprecations')
        ->and(explode("\n", trim($cache['with']['path'])))->toBe(['var/phpstan/full', 'var/phpstan/deprecations']);
});

it('saves the quality caches on main so every pull request can restore them', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');

    expect($workflow['on']['push']['branches'])->toBe(['main'])
        ->and($workflow['on'])->toHaveKeys(['pull_request', 'merge_group']);
});

it('runs the advisory PHPStan deprecation pass only on main pushes', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/code-quality-and-styling.yml');
    $steps = $workflow['jobs']['quality']['steps'];
    $step = $steps[array_search('Run PHPStan deprecation rules', array_column($steps, 'name'), true)];

    expect($step['run'])->toBe('composer phpstan:deprecations')
        ->and($step['if'])->toBe("github.event_name == 'push'")
        ->and($step['continue-on-error'])->toBeTrue();
});
