<?php

declare(strict_types=1);

use Capell\Tests\Support\CommandFixture;
use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Yaml\Yaml;

// Filament 5.12.5 reached the merge queue on 2026-12-06 without a pull request: Test All ran
// `composer update`, so the release rejected unrelated pull requests. Pull requests and the
// queue now install composer.lock, and new Filament releases arrive as their own pull request.

function dependencyLockFixture(string $laravel = 'v13.45.0'): CommandFixture
{
    $fixture = new CommandFixture;
    // The prepare script's own guards (local Composer paths) have their own tests.
    $fixture->fake('php');
    $fixture->files->copy('scripts/prepare-test-all-dependencies.php');
    $fixture->files->copy('scripts/propose-dependency-update.php');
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

it('proposes a new Filament release as its own pull request branch with the updated lock', function (): void {
    $fixture = dependencyLockFixture();
    $updated = dependencyLock([
        'filament/filament' => 'v5.12.5',
        'filament/support' => 'v5.12.5',
        'laravel/framework' => 'v13.45.0',
    ], ['orchestra/testbench' => 'v11.3.1']);
    $fixture->fake('composer', 'file_put_contents("composer.lock", ' . var_export($updated, true) . ');');
    try {
        $process = $fixture->run([
            PHP_BINARY, 'scripts/propose-dependency-update.php', '--name=Filament', '--primary=filament/filament',
            '--output=plan', '--run-url=https://example.test/runs/1', 'filament/*',
        ]);
        $plan = json_decode((string) file_get_contents($fixture->files->root . '/plan/plan.json'), true, flags: JSON_THROW_ON_ERROR);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(composerCalls($fixture))->toBe([[
                'update', 'filament/*', '--with-all-dependencies', '--no-install', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress',
            ]])
            ->and($plan['changed'])->toBeTrue()
            ->and($plan['branch'])->toBe('deps/filament-5.12.5')
            ->and($plan['branch_prefix'])->toBe('deps/filament-')
            ->and($plan['title'])->toBe('Update Filament to 5.12.5')
            ->and($plan['body'])->toContain('| `filament/filament` | 5.12.2 | 5.12.5 |', '| `filament/support` | 5.12.2 | 5.12.5 |', 'https://example.test/runs/1')
            ->and($plan['body'])->not->toContain('laravel/framework')
            ->and(file_get_contents($fixture->files->root . '/plan/composer.lock'))->toBe($updated)
            // The proposer checks this against the blob GitHub stores, so it must be git's blob SHA.
            ->and($plan['lock_blob_sha'])->toBe(sha1('blob ' . strlen($updated) . "\0" . $updated));
    } finally {
        $fixture->close();
    }
});

it('writes no pull request when the lock is current, and no plan at all when the update fails', function (): void {
    $fixture = dependencyLockFixture();
    try {
        $current = $fixture->run([PHP_BINARY, 'scripts/propose-dependency-update.php', '--name=Filament', '--primary=filament/filament', '--output=current', 'filament/*']);
        expect($current->getExitCode())->toBe(0, $current->getErrorOutput())
            ->and(json_decode((string) file_get_contents($fixture->files->root . '/current/plan.json'), true))->toBe(['changed' => false, 'branch_prefix' => 'deps/filament-'])
            ->and(is_file($fixture->files->root . '/current/composer.lock'))->toBeFalse();

        // A release of one of Filament's dependencies alone is Dependabot's to propose.
        $dependencyOnly = dependencyLock([
            'filament/filament' => 'v5.12.2',
            'filament/support' => 'v5.12.2',
            'guzzlehttp/psr7' => '2.13.7',
            'laravel/framework' => 'v13.45.0',
        ], ['orchestra/testbench' => 'v11.3.1']);
        $fixture->fake('composer', 'file_put_contents("composer.lock", ' . var_export($dependencyOnly, true) . ');');
        $transitive = $fixture->run([PHP_BINARY, 'scripts/propose-dependency-update.php', '--name=Filament', '--primary=filament/filament', '--output=transitive', 'filament/*']);
        expect($transitive->getExitCode())->toBe(0, $transitive->getErrorOutput())
            ->and(json_decode((string) file_get_contents($fixture->files->root . '/transitive/plan.json'), true)['changed'])->toBeFalse();

        $fixture->fake('composer', 'exit(2);');
        $failed = $fixture->run([PHP_BINARY, 'scripts/propose-dependency-update.php', '--name=Filament', '--primary=filament/filament', '--output=failed', 'filament/*']);
        expect($failed->getExitCode())->toBe(2)
            ->and(file_exists($fixture->files->root . '/failed/plan.json'))->toBeFalse();
    } finally {
        $fixture->close();
    }
});

it('opens the update pull request from main only, with credentials kept away from repository code', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/dependency-update-pr.yml');
    $resolve = $workflow['jobs']['resolve'];
    $propose = $workflow['jobs']['propose'];
    $proposes = static fn (string $event, string $ref): bool => new WorkflowConditionEvaluator([
        'github.event_name' => $event,
        'github.ref' => $ref,
    ])->evaluate($propose['if']);

    expect($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and($workflow['on']['schedule'])->not->toBeEmpty()
        ->and(json_encode($resolve))->not->toContain('secrets.')
        ->and(array_column($resolve['strategy']['matrix']['include'], 'name'))->toBe(array_column($propose['strategy']['matrix']['include'], 'name'))
        ->and(array_filter($propose['steps'], static fn (array $step): bool => isset($step['run'])))->toBe([])
        ->and($propose['permissions'])->toBe(['contents' => 'read', 'actions' => 'write'])
        ->and($proposes('schedule', 'refs/heads/main'))->toBeTrue()
        ->and($proposes('workflow_dispatch', 'refs/heads/main'))->toBeTrue()
        ->and($proposes('pull_request', 'refs/pull/1/merge'))->toBeFalse()
        ->and($proposes('workflow_dispatch', 'refs/heads/feature'))->toBeFalse();
});
