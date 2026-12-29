<?php

declare(strict_types=1);
use Capell\Tests\Support\CommandFixture;
use Capell\Tests\Support\WorkflowConditionEvaluator;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../Support/DomQuery.php';

it('recreates only the current worker database before sharded tests', function (bool $worker): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/capell-parallel-database-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700, true);
    $database = $directory . '/database.sqlite';
    $workerDatabase = $database . '_test_7';
    $otherDatabase = $database . '_test_8';
    foreach ([$database, $workerDatabase, $otherDatabase] as $file) {
        file_put_contents($file, 'previous database');
    }

    try {
        $bootstrap = <<<'PHP'
            <?php
            require 'vendor/autoload.php';
            $exceptionHandler = get_exception_handler();
            $errorHandler = get_error_handler();
            require 'tests/Support/ParallelDatabaseBootstrap.php';
            if (get_exception_handler() !== $exceptionHandler || get_error_handler() !== $errorHandler) {
                throw new RuntimeException('Parallel database bootstrap leaked global handlers.');
            }
            PHP;
        file_put_contents($directory . '/bootstrap.php', $bootstrap);
        // Use the runner's public CLI so its configuration exists before
        // Laravel restores PHPUnit's error handler during application teardown.
        $process = new Process([
            PHP_BINARY, 'vendor/bin/phpunit', '--no-configuration',
            '--bootstrap=' . $directory . '/bootstrap.php', '--list-tests', $directory,
        ], $root, [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'DB_URL' => '',
            'PARATEST' => $worker ? '1' : '0',
            'TEST_TOKEN' => '7',
            'UNIQUE_TEST_TOKEN' => '7_' . bin2hex(random_bytes(6)),
        ]);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $process->setTimeout(300);

        expect($process->run())->toBe(0, $process->getOutput() . $process->getErrorOutput())
            ->and(is_file($workerDatabase))->toBe(! $worker)
            ->and(file_get_contents($database))->toBe('previous database')
            ->and(file_get_contents($otherDatabase))->toBe('previous database');
    } finally {
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);
    }
})->with(['discovery' => false, 'parallel worker' => true]);

it('starts sentinel independently of the still failing fast PR gate', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/test-full.yml');
    $jobs = $workflow['jobs'];
    $sentinelRuns = static fn (array $context): bool => new WorkflowConditionEvaluator($context + [
        'github.actor' => 'octocat',
        'github.event_name' => 'merge_group',
        'needs.matrix.result' => 'success',
        'inputs.cell' => '',
    ])->evaluate($jobs['sentinel']['if']);

    expect($jobs['sentinel']['needs'])->toBe(['matrix'])
        // Fast-gate failures cannot keep the sentinel from starting, and the full matrix
        // is reserved for the merge queue, a manual dispatch or a reusable-workflow call.
        ->and($sentinelRuns([]))->toBeTrue()
        ->and($sentinelRuns(['github.event_name' => 'workflow_dispatch']))->toBeTrue()
        ->and($sentinelRuns(['github.event_name' => 'pull_request']))->toBeFalse()
        ->and($sentinelRuns(['github.event_name' => 'workflow_dispatch', 'inputs.cell' => 'unit-core']))->toBeFalse()
        ->and($sentinelRuns(['needs.matrix.result' => 'failure']))->toBeFalse()
        ->and($sentinelRuns(['github.actor' => 'dependabot[bot]']))->toBeFalse()
        ->and($jobs['fast-pr']['uses'])->toBe('./.github/workflows/test-fast-pr.yml')
        ->and($jobs['fast-pr']['continue-on-error'] ?? false)->toBeFalse()
        ->and($workflow['concurrency']['cancel-in-progress'])->toBeTrue();

    $fastPrRuns = static fn (array $context): bool => new WorkflowConditionEvaluator($context + [
        'github.actor' => 'octocat',
        'github.event_name' => 'pull_request',
        'github.event.pull_request.draft' => false,
    ])->evaluate($jobs['fast-pr']['if']);
    expect($fastPrRuns([]))->toBeTrue()
        ->and($fastPrRuns(['github.event.pull_request.draft' => true]))->toBeFalse()
        ->and($fastPrRuns(['github.event_name' => 'merge_group']))->toBeFalse()
        ->and($fastPrRuns(['github.actor' => 'dependabot[bot]']))->toBeFalse();
    foreach (['test-behaviour', 'test-unit', 'test-portability'] as $job) {
        expect($jobs[$job]['needs'])->toBe(['sentinel', 'matrix']);
    }

    $fast = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/test-fast-pr.yml');
    expect($fast['jobs']['test']['continue-on-error'] ?? false)->toBeFalse()
        ->and($fast['jobs']['test']['strategy']['matrix']['include'])->not->toBeEmpty();
});

it('runs every phpunit suite, Arch included, in the fast pull request gate', function (): void {
    $root = dirname(__DIR__, 2);
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $configuration = simplexml_load_file($root . '/phpunit.xml') ?: throw new RuntimeException('phpunit.xml cannot be read.');
    $suites = [];
    foreach ($configuration->xpath('/phpunit/testsuites/testsuite') ?: [] as $suite) {
        $suites[(string) $suite['name']] = array_map(strval(...), $suite->xpath('directory') ?: []);
    }

    $fast = Yaml::parseFile($root . '/.github/workflows/test-fast-pr.yml');
    $gateSteps = array_values(array_filter($fast['jobs']['test']['steps'], static fn (array $step): bool => ($step['run'] ?? '') === 'composer run test:fast:ci'));

    $shards = $fast['jobs']['test']['strategy']['matrix']['include'];

    // Any option that narrows the run, another configuration file or a path argument on the gate's command
    // would leave Arch to the merge queue, and so would a group exclusion or an emptied Arch suite in phpunit.xml.
    expect($gateSteps)->toHaveCount(1)
        // A skipped or ignored gate step, or an environment variable that could smuggle in an option, narrows the run too.
        ->and(array_diff(array_keys($gateSteps[0]), ['name', 'env', 'run']))->toBe([])
        ->and(array_keys($gateSteps[0]['env']))->toBe(['PEST_JUNIT_LOG', 'PEST_SHARD'])
        // Every shard of the set runs once; a missing one would leave its tests unrun.
        ->and(array_column($shards, 'shard'))->toEqualCanonicalizing(range(1, count($shards)))
        ->and(array_unique(array_column($shards, 'total_shards')))->toBe([count($shards)])
        ->and($gateSteps[0]['env']['PEST_SHARD'])->toBe('${{ matrix.shard }}/${{ matrix.total_shards }}')
        ->and($suites['Arch'] ?? [])->toBe(['./packages/*/tests/Arch'])
        ->and($configuration->xpath('/phpunit/groups'))->toBeEmpty()
        ->and($configuration->xpath('/phpunit[@defaultTestSuite]'))->toBeEmpty()
        ->and($configuration->xpath('/phpunit/testsuites/testsuite[@name="Arch"]/directory[@suffix="Test.php"]'))->toHaveCount(1)
        ->and($configuration->xpath('/phpunit/testsuites/testsuite/exclude[contains(., "Arch")]'))->toBeEmpty();
    // Only a run with a seed names an order. An order or seed option on the usual run makes the runner
    // warn, and a warning ends the run red with nothing but passed tests.
    $order = ' ${PEST_RANDOM_SEED:+--order-by=random --random-order-seed=$PEST_RANDOM_SEED}';
    expect(substr_count((string) $composer['scripts']['test:fast:ci'], $order))->toBe(1);
    foreach (['test:fast', 'test:fast:ci'] as $script) {
        $command = str_replace($order, '', (string) $composer['scripts'][$script]);
        expect($command)->toBeString()
            // A call to another script could hide a filter; only the @php launcher is expected.
            ->and($command)->not->toMatch('/@(?!php\\b)/')
            ->and($command)->toMatch('/--configuration=phpunit\\.xml(?!\\S)/')
            ->and(array_diff(
                preg_match_all('/ (--[a-z-]+)/', (string) preg_replace('/\$\{[^}]*\}/', 'x', (string) $command), $options) ? $options[1] : [],
                ['--colors', '--parallel', '--processes', '--compact', '--shard', '--stop-on-error', '--stop-on-failure', '--log-junit', '--configuration'],
            ))->toBe([], 'only options that do not narrow the run are allowed on the gate command')
            ->and(preg_replace('/\$\{[^}]*\}/', 'x', (string) $command))->not->toMatch('/vendor\/bin\/pest(?: --[^ ]+)* [^-]/');
    }
});

it('configures isolated matrix jobs and retains portable runner safety flags', function (): void {
    $root = dirname(__DIR__, 2);
    $workflow = Yaml::parseFile($root . '/.github/workflows/test-full.yml');
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $configuration = new DOMDocument;
    $configuration->load($root . '/phpunit.xml');
    expect($workflow['on'])->toHaveKeys(['pull_request', 'workflow_dispatch'])
        ->and($workflow['env']['CACHE_STORE'])->toBe('array')
        ->and($workflow['jobs']['fast-pr']['uses'])->toBe('./.github/workflows/test-fast-pr.yml')
        // A worker without a limit takes the whole runner down instead of failing one test.
        ->and(domElement(new DOMXPath($configuration), '/phpunit/php/ini[@name="memory_limit"]')->getAttribute('value'))->toMatch('/^[1-9]\d*[MG]$/');
    foreach (['behaviour', 'unit', 'portability'] as $kind) {
        $job = $workflow['jobs']['test-' . $kind];
        expect($job['strategy']['fail-fast'])->toBeFalse()
            ->and($job['strategy']['matrix'])->toBe('${{ fromJSON(needs.matrix.outputs.' . $kind . ') }}')
            ->and($job['env']['PAO_DISABLE'])->toBe(1);
        $fixture = new CommandFixture;
        $fixture->fake('php');
        $cell = ['id' => 'fixture-cell', 'laravel' => '13.*', 'testbench' => '11.*'];
        try {
            foreach ($job['steps'] as $step) {
                if (! isset($step['run'])) {
                    continue;
                }

                if (! str_starts_with($step['name'], 'Prepare exact framework') && ! str_starts_with($step['name'], 'Run ')) {
                    continue;
                }

                $command = $step['run'];
                foreach ($cell as $key => $value) {
                    $command = str_replace('${{ matrix.' . $key . ' }}', $value, $command);
                }

                $environment = [];
                if (str_starts_with($step['name'], 'Prepare exact framework')) {
                    // Pull requests and the merge queue leave latest-dependencies unset, so they install the lock.
                    expect($step['env']['TEST_DEPENDENCIES'])->toBe("\${{ inputs.latest-dependencies && 'latest' || 'locked' }}");
                    $environment['TEST_DEPENDENCIES'] = 'locked';
                }

                $process = $fixture->run(['bash', '-eu', '-c', $command], $environment);
                expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
            }

            expect(array_column($fixture->calls('php'), 'arguments'))->toBe([
                ['scripts/prepare-test-all-dependencies.php', '--laravel=13.*', '--testbench=11.*', '--dependencies=locked'],
                [$kind === 'portability' ? 'scripts/run-test-all-portability-cell.php' : 'scripts/run-test-all-cell.php', '--cell=fixture-cell', '--output-dir=test-all-results'],
            ])->and($fixture->calls('composer'))->toBe([]);
        } finally {
            $fixture->close();
        }
    }

    foreach (['test:unit', 'test:fast', 'test:fast:ci', 'test:all', 'test:all:ci', 'test:tia', 'test:shards'] as $script) {
        // This runner does not support paratest's PHP passthrough flag.
        expect($composer['scripts'][$script])->not->toContain('--passthru-php');
    }

    // Required evidence paths and non-empty portability suites are release safety contracts.
    expect($composer['scripts']['test:database:ci'])->toContain('${PEST_JUNIT_LOG:?')
        ->and($composer['scripts']['test:database:package:ci'])->toContain('${PEST_TEST_SUITE:?', '${PEST_TEST_GROUP:?')
        ->and($composer['scripts']['test:database:portability:ci'])->toContain('--group=database-portability', '--fail-on-empty-test-suite');
});

it('requires the exact metric identities emitted by the current matrix', function (): void {
    require_once dirname(__DIR__, 2) . '/scripts/test-all/TestAllMatrix.php';
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/test-full.yml');
    $steps = array_column($workflow['jobs']['engineering-metrics']['steps'], null, 'id');
    $script = $steps['engineering-metrics']['run'];
    $directory = sys_get_temp_dir() . '/capell-metric-identities-' . bin2hex(random_bytes(8));
    mkdir($directory . '/engineering-metrics', 0777, true);
    file_put_contents($directory . '/aggregate.sh', $script);
    $behaviour = TestAllMatrix::behaviour();
    $unit = TestAllMatrix::unit();
    $files = [];
    foreach ([...$behaviour, ...$unit] as $cell) {
        if ($cell['laravel'] !== '13.*') {
            continue;
        }

        $suite = $cell['test_suite_slug'] ?? strtolower($cell['test_suite']);
        $package = $cell['package_slug'] ?? $cell['package'];
        $file = $directory . sprintf('/engineering-metrics/engineering-metrics-%s-%s.json', $suite, $package);
        $job = $workflow['jobs'][$suite === 'unit' ? 'test-unit' : 'test-behaviour'];
        $producer = array_column($job['steps'], null, 'name')['Write engineering metrics artifact']['run'];
        $producer = str_replace([
            '${{ matrix.test_suite_slug }}', '${{ matrix.package_slug || matrix.package }}', '${{ matrix.package_slug }}',
        ], [$suite, $package, $package], $producer);
        $write = new Process(['bash', '-eu', '-c', $producer], $directory . '/engineering-metrics', [
            'TESTS' => '1', 'ASSERTIONS' => '2', 'PHPSTAN_LEVEL' => '10',
            'PATH' => dirname(PHP_BINARY) . PATH_SEPARATOR . getenv('PATH'),
        ]);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $write->setTimeout(300);

        expect($write->run())->toBe(0, $write->getErrorOutput())
            ->and(is_file($file))->toBeTrue();
        $files[] = $file;
    }

    try {
        $process = new Process(['bash', 'aggregate.sh'], $directory, [
            'BEHAVIOUR_MATRIX' => json_encode(['include' => $behaviour], JSON_THROW_ON_ERROR),
            'UNIT_MATRIX' => json_encode(['include' => $unit], JSON_THROW_ON_ERROR),
            'GITHUB_OUTPUT' => $directory . '/output',
            'PATH' => dirname(PHP_BINARY) . PATH_SEPARATOR . getenv('PATH'),
        ]);
        expect($process->run())->toBe(0)
            ->and(file_get_contents($directory . '/output'))->toContain('tests=' . count($files));
        // Preserve the count: the old count-only guard accepted this wrong cell.
        rename($files[0], $directory . '/engineering-metrics/unexpected.json');
        expect($process->run())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain(basename($files[0]), 'unexpected.json');
    } finally {
        foreach (glob($directory . '/engineering-metrics/*') ?: [] as $file) {
            unlink($file);
        }

        foreach (glob($directory . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        rmdir($directory . '/engineering-metrics');
        rmdir($directory);
    }
});
