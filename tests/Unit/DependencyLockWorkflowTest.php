<?php

declare(strict_types=1);

use Capell\Tests\Support\CommandFixture;
use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

// Filament 5.12.5 reached the merge queue on 2026-12-06 without a pull request: Test All ran
// `composer update`, so the release rejected unrelated pull requests. Pull requests and the
// queue now install composer.lock, and Dependabot's filament group proposes new releases.

function dependencyLockFixture(string $laravel = 'v13.45.0'): CommandFixture
{
    $fixture = new CommandFixture;
    // The prepare script's own guards (local Composer paths) have their own tests.
    $fixture->fake('php');
    $fixture->files->copy('scripts/prepare-test-all-dependencies.php');
    $fixture->files->copy('scripts/test-all/ProcessRunner.php');
    $fixture->files->write('composer.lock', dependencyLock([
        'filament/filament' => 'v5.12.2',
        'filament/support' => 'v5.12.2',
        'laravel/framework' => $laravel,
    ], ['orchestra/testbench' => 'v11.3.1']));

    return $fixture;
}

/**
 * @param  array<string, string>  $packages
 * @param  array<string, string>  $development
 */
function dependencyLock(array $packages, array $development = []): string
{
    $entries = static fn (array $versions): array => array_map(
        static fn (string $name, string $version): array => ['name' => $name, 'version' => $version, 'time' => '2026-12-06T12:50:23+00:00'],
        array_keys($versions),
        $versions,
    );

    return json_encode(['packages' => $entries($packages), 'packages-dev' => $entries($development)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
}

/** @return list<list<string>> */
function composerCalls(CommandFixture $fixture): array
{
    return array_column($fixture->calls('composer'), 'arguments');
}

it('installs composer.lock for pull requests and the queue, and updates only when asked for the newest releases', function (): void {
    $fixture = dependencyLockFixture();
    try {
        $locked = $fixture->run([PHP_BINARY, 'scripts/prepare-test-all-dependencies.php', '--laravel=13.*', '--testbench=11.*']);
        expect($locked->getExitCode())->toBe(0, $locked->getErrorOutput())
            ->and(composerCalls($fixture))->toBe([
                ['run', 'check:composer-lock'],
                ['install', '--no-interaction', '--no-progress', '--ansi', '--optimize-autoloader'],
            ]);

        $fixture->files->write('commands.jsonl', '');
        $latest = $fixture->run([PHP_BINARY, 'scripts/prepare-test-all-dependencies.php', '--laravel=13.*', '--testbench=11.*', '--dependencies=latest']);
        expect($latest->getExitCode())->toBe(0, $latest->getErrorOutput())
            ->and(composerCalls($fixture))->toContain(['update', '--no-interaction', '--no-progress', '--ansi', '--optimize-autoloader', '--with-all-dependencies', '-W'])
            ->and(array_column(composerCalls($fixture), 0))->not->toContain('install');
    } finally {
        $fixture->close();
    }
});

it('refuses to test a lock that pins a different Laravel major than the cell asks for', function (): void {
    $fixture = dependencyLockFixture('v12.40.0');
    try {
        $process = $fixture->run([PHP_BINARY, 'scripts/prepare-test-all-dependencies.php', '--laravel=13.*', '--testbench=11.*']);

        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain('composer.lock pins laravel/framework 12.40.0, which is not 13.*')
            ->and(composerCalls($fixture))->toBe([]);
    } finally {
        $fixture->close();
    }
});

it('wires the newest releases into the nightly run only', function (): void {
    $root = dirname(__DIR__, 2);
    $nightly = Yaml::parseFile($root . '/.github/workflows/nightly-main.yml')['jobs'];
    $queue = Yaml::parseFile($root . '/.github/workflows/merge-queue-test-all.yml')['jobs'];
    $full = Yaml::parseFile($root . '/.github/workflows/test-full.yml');
    $fastSteps = array_column(Yaml::parseFile($root . '/.github/workflows/test-fast-pr.yml')['jobs']['test']['steps'], null, 'name');
    $runs = static fn (string $condition, bool $fresh, string $cacheHit = ''): bool => new WorkflowConditionEvaluator([
        'inputs.fresh-dependencies' => $fresh,
        'steps.php-cache.outputs.cache-hit' => $cacheHit,
    ])->evaluate($condition);
    $locked = $fastSteps['Install locked PHP dependencies'];
    $latest = $fastSteps['Update to the newest PHP dependencies'];

    $prepareSteps = [];
    foreach ($full['jobs'] as $name => $job) {
        foreach ($job['steps'] ?? [] as $step) {
            if (str_contains($step['run'] ?? '', 'prepare-test-all-dependencies.php')) {
                $prepareSteps[] = $name;
                expect($step['run'])->toContain('--dependencies="$TEST_DEPENDENCIES"')
                    ->and($step['env']['TEST_DEPENDENCIES'])->toBe("\${{ inputs.latest-dependencies && 'latest' || 'locked' }}");
            }
        }
    }

    expect($prepareSteps)->toBe(['sentinel', 'test-behaviour', 'test-unit', 'test-portability'])
        ->and($nightly['test-all']['with'])->toBe(['latest-dependencies' => true])
        ->and($nightly['latest-dependencies']['with']['fresh-dependencies'])->toBeTrue()
        ->and($queue['full-matrix']['with'])->toBe(['merge_queue_evidence' => true])
        ->and($full['on']['workflow_call']['inputs']['latest-dependencies']['default'])->toBeFalse()
        ->and($locked['run'])->toBe('composer install --no-interaction --no-progress --ansi --optimize-autoloader')
        ->and($runs($locked['if'], fresh: false))->toBeTrue()
        ->and($runs($locked['if'], fresh: false, cacheHit: 'true'))->toBeFalse()
        ->and($runs($locked['if'], fresh: true))->toBeFalse()
        ->and($runs($latest['if'], fresh: false))->toBeFalse()
        ->and($runs($latest['if'], fresh: true))->toBeTrue();

    // Update Pest shards saves its vendor tree under the Fast PR gate's key, so it must install the lock too.
    $shards = array_column(Yaml::parseFile($root . '/.github/workflows/update-pest-shards.yml')['jobs']['update-shards']['steps'], null, 'name');
    expect($shards['Cache Dependencies PHP']['with']['key'])->toBe($fastSteps['Cache Dependencies PHP']['with']['key'])
        ->and($shards['Install locked PHP dependencies']['run'])->toBe($locked['run'])
        ->and(json_encode($shards))->not->toContain('composer update');
});

it('lets every job of the nightly run end after a failure, and stops a pull request at the first one', function (): void {
    $workflows = dirname(__DIR__, 2) . '/.github/workflows/';
    $stopsAtFirst = Yaml::parseFile($workflows . 'test-fast-pr.yml')['jobs']['test']['strategy']['fail-fast'];
    $jobs = Yaml::parseFile($workflows . 'test-full.yml')['jobs'];
    $runsAfterRedSentinel = static fn (string $job, bool $latest): bool => new WorkflowConditionEvaluator([
        'github.actor' => 'somebody',
        'github.event_name' => $latest ? 'schedule' : 'merge_group',
        'inputs.cell' => '',
        'inputs.latest-dependencies' => $latest,
        'needs.matrix.result' => 'success',
        'needs.sentinel.result' => 'failure',
    ])->evaluate($jobs[$job]['if']);

    $stops = static fn (array $inputs): bool => new WorkflowConditionEvaluator($inputs + [
        'inputs.fresh-dependencies' => false,
        'inputs.lowest-dependencies' => false,
        'inputs.php-version' => '8.4',
        'inputs.random-order-seed' => '',
    ])->evaluate($stopsAtFirst);

    expect($stops([]))->toBeTrue()
        ->and($stops(['inputs.fresh-dependencies' => true]))->toBeFalse()
        ->and($stops(['inputs.lowest-dependencies' => true]))->toBeFalse()
        ->and($stops(['inputs.php-version' => '8.5']))->toBeFalse()
        ->and($stops(['inputs.random-order-seed' => '7']))->toBeFalse();

    foreach (['test-behaviour', 'test-unit', 'test-portability'] as $job) {
        expect($jobs[$job]['strategy']['fail-fast'])->toBeFalse()
            ->and($runsAfterRedSentinel($job, true))->toBeTrue()
            ->and($runsAfterRedSentinel($job, false))->toBeFalse();
    }
});
