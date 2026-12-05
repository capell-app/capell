#!/usr/bin/env php
<?php

declare(strict_types=1);

if (! function_exists('throw_if')) {
    /** @param class-string<Throwable> $exception */
    function throw_if(mixed $condition, string $exception, string $message): void
    {
        if ($condition) {
            throw new $exception($message);
        }
    }
}

if (! function_exists('throw_unless')) {
    /** @param class-string<Throwable> $exception */
    function throw_unless(mixed $condition, string $exception, string $message): void
    {
        throw_if(! $condition, $exception, $message);
    }
}

require __DIR__ . '/release/ReleaseEngine.php';
require __DIR__ . '/release/BuildReleaseNotesAction.php';

use Capell\Release\PlanValidator;
use Capell\Release\ProcessCommandRunner;
use Capell\Release\ReleaseEngine;
use Capell\Release\ReleaseException;
use Capell\Release\SourceReleaseNotesRunner;

$configuredRoot = getenv('CAPELL_RELEASE_SOURCE_ROOT');
$root = is_string($configuredRoot) && $configuredRoot !== ''
    ? realpath($configuredRoot)
    : dirname(__DIR__);

if (! is_string($root) || ! file_exists($root . '/.git')) {
    fwrite(STDERR, "CAPELL_RELEASE_SOURCE_ROOT must name a Git checkout.\n");
    exit(1);
}
$command = $argv[1] ?? '';

// Plans written before per-package maturity existed lack the field; default
// it to stable explicitly at load time so the validator can stay strict.
$normalizeMaturity = static function (array $plan): array {
    foreach (['ledger', 'external_ledger', 'packages'] as $section) {
        foreach ($plan[$section] ?? [] as $index => $entry) {
            $plan[$section][$index]['maturity'] ??= 'stable';
        }
    }

    return $plan;
};
try {
    if ($command === 'plan') {
        $baseline = null;
        $from = null;
        $bumps = [];
        $dependenciesFrom = null;
        foreach (array_slice($argv, 2) as $argument) {
            if (str_starts_with($argument, '--baseline-version=')) {
                $baseline = substr($argument, 19);
            }
            if (str_starts_with($argument, '--from=')) {
                $from = substr($argument, 7);
            }
            if (str_starts_with($argument, '--bump=')) {
                $value = substr($argument, 7);
                throw_unless(str_contains($value, '='), ReleaseException::class, 'Bumps use --bump=package=patch|minor|major.');
                [$package, $type] = explode('=', $value, 2);
                $bumps[$package] = $type;
            }
            if (str_starts_with($argument, '--dependencies-from=')) {
                $dependenciesFrom = substr($argument, 20);
            }
        }
        $previous = $from === null ? null : $normalizeMaturity(json_decode((string) file_get_contents($from), true, 512, JSON_THROW_ON_ERROR));
        $version = $baseline ?? 'incremental';
        throw_unless(is_string($version), ReleaseException::class, 'plan requires --baseline-version or --from.');
        $externalLedger = [];
        if ($dependenciesFrom !== null) {
            $dependencyPlan = $normalizeMaturity(json_decode((string) file_get_contents($dependenciesFrom), true, 512, JSON_THROW_ON_ERROR));
            (new PlanValidator)->validate($dependencyPlan);
            $externalLedger = [...($dependencyPlan['external_ledger'] ?? []), ...$dependencyPlan['ledger']];
        }
        echo json_encode(new ReleaseEngine($root)->plan($version, $previous, $bumps, $externalLedger), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'raise-floors') {
        $version = $argv[2] ?? null;
        throw_if($version === null, ReleaseException::class, 'raise-floors requires the release version.');
        foreach (new ReleaseEngine($root)->raiseFloors($version) as $changedPath) {
            echo $changedPath . PHP_EOL;
        }

        exit(0);
    }
    $path = $argv[2] ?? null;
    throw_if($path === null, ReleaseException::class, $command . ' requires a plan path.');
    $plan = $normalizeMaturity(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
    (new PlanValidator)->validate($plan);
    new ReleaseEngine($root)->assertPlanFloors($plan);
    if ($command === 'validate') {
        PlanValidator::assertDeclaredMaturity($plan, json_decode((string) file_get_contents($root . '/config/release-packages.json'), true, 512, JSON_THROW_ON_ERROR));
        echo "Plan is valid.\n";
        exit(0);
    }
    $runner = new ProcessCommandRunner;
    $engine = new ReleaseEngine($root, $command === 'publish' ? new SourceReleaseNotesRunner($runner, $root, $plan) : $runner);
    if ($command === 'publish') {
        $engine->publish($plan, $path);
        $aggregateTag = $engine->publishAggregateTag($plan);
        echo 'Publication completed.' . ($aggregateTag === null ? '' : ' Aggregate tag ' . $aggregateTag . ' pushed.') . "\n";
        exit(0);
    }
    if ($command === 'verify') {
        // Report every tenth package and the last, so the verification of a long plan is never silent.
        $engine->verify($plan, $path, static function (int $checked, int $total, string $name): void {
            if ($checked % 10 === 0 || $checked === $total) {
                fwrite(STDERR, sprintf("verify: %d of %d packages checked (last %s)\n", $checked, $total, $name));
            }
        });
        $engine->verifyAggregateTag($plan);
        echo "Remote release verified.\n";
        exit(0);
    }
    throw new ReleaseException(sprintf('Unknown command %s.', $command));
} catch (Throwable $throwable) {
    fwrite(STDERR, $throwable->getMessage() . PHP_EOL);
    exit(1);
}
