<?php

declare(strict_types=1);

/*
 * Updates one family of packages in composer.lock and writes the pull request that
 * proposes it, for families Dependabot cannot update. Filament's plugins require the
 * exact Filament version, so Dependabot's one-package-at-a-time resolver reports
 * "update_not_possible" and never opens a Filament pull request.
 *
 * Usage: php scripts/propose-dependency-update.php --name=Filament --primary=filament/filament
 *            --output=<dir> [--root=<checkout>] [--run-url=<url>] <package pattern>...
 *
 * Writes <dir>/plan.json. When the lock changed it also writes <dir>/composer.lock and
 * the plan names the branch, title, body and the lock's git blob SHA. It never writes a
 * plan after a failed update, so the proposing job cannot act on a stale lock.
 */

require_once __DIR__ . '/test-all/ProcessRunner.php';

$parsedOptions = getopt('', ['name:', 'primary:', 'output:', 'root:', 'run-url:'], $restIndex);
$options = is_array($parsedOptions) ? $parsedOptions : [];
$patterns = array_slice($argv, $restIndex);
$name = $options['name'] ?? null;
$primary = $options['primary'] ?? null;
$output = $options['output'] ?? null;
$root = $options['root'] ?? dirname(__DIR__);
$runUrl = $options['run-url'] ?? null;

if (! is_string($name) || ! is_string($primary) || ! is_string($output) || ! is_string($root) || $patterns === []) {
    fwrite(STDERR, 'Usage: php scripts/propose-dependency-update.php --name=<label> --primary=<package> --output=<dir> [--root=<dir>] [--run-url=<url>] <pattern>...' . PHP_EOL);

    exit(2);
}

/** @return array<string, array{version: string, time: string}> */
$readLock = static function (string $path): array {
    $lock = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $packages = [];
    foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
        $packages[$package['name']] = [
            'version' => ltrim((string) $package['version'], 'v'),
            'time' => (string) ($package['time'] ?? ''),
        ];
    }

    ksort($packages);

    return $packages;
};

$lockPath = $root . '/composer.lock';
$before = $readLock($lockPath);

// Lock-only: no vendor tree, no plugins and no scripts, so nothing from the updated
// packages runs here. The pull request's own checks run the code.
$exitCode = ProcessRunner::run([
    'composer', 'update', ...$patterns,
    '--with-all-dependencies', '--no-install', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress',
], $root);

if ($exitCode !== 0) {
    fwrite(STDERR, sprintf('composer update %s failed with exit code %d.' . PHP_EOL, implode(' ', $patterns), $exitCode));

    exit($exitCode);
}

$after = $readLock($lockPath);
$changes = [];
foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $package) {
    $from = $before[$package]['version'] ?? null;
    $to = $after[$package]['version'] ?? null;
    if ($from !== $to) {
        $changes[$package] = [$from, $to];
    }
}

ksort($changes);

if (! is_dir($output) && ! mkdir($output, 0777, true) && ! is_dir($output)) {
    fwrite(STDERR, 'Unable to create ' . $output . PHP_EOL);

    exit(2);
}

$branchPrefix = sprintf('deps/%s-', strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-')));

if ($changes === []) {
    file_put_contents($output . '/plan.json', json_encode([
        'changed' => false,
        'branch_prefix' => $branchPrefix,
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    fwrite(STDOUT, sprintf('composer.lock already has the newest %s releases.' . PHP_EOL, $name));

    exit(0);
}

$version = $after[$primary]['version'] ?? null;
if ($version === null || ! isset($changes[$primary])) {
    // A family update that leaves its primary package alone still deserves a pull
    // request; name it by the lock's content so each distinct update gets its own branch.
    $version = substr(sha1(implode("\n", array_map(
        static fn (string $package, array $change): string => $package . ' ' . ($change[1] ?? 'removed'),
        array_keys($changes),
        $changes,
    ))), 0, 12);
    $title = sprintf('Update %s dependencies (%s)', $name, $version);
} else {
    $title = sprintf('Update %s to %s', $name, $version);
}

$rows = array_map(
    static fn (string $package, array $change): string => sprintf(
        '| `%s` | %s | %s |',
        $package,
        $change[0] ?? 'not installed',
        $change[1] ?? 'removed',
    ),
    array_keys($changes),
    $changes,
);
$released = $after[$primary]['time'] ?? '';
$body = implode("\n", array_filter([
    sprintf(
        '**Problem.** Dependabot cannot update %s: each %s plugin requires the exact %s version, so it reports the update as not possible and opens no pull request.',
        $name,
        $name,
        $name,
    ),
    '',
    sprintf('**Change.** `composer update %s --with-all-dependencies` moves these packages in `composer.lock`:', implode(' ', $patterns)),
    '',
    '| Package | From | To |',
    '| --- | --- | --- |',
    ...$rows,
    '',
    $released !== '' && isset($changes[$primary]) ? sprintf('`%s` %s was published at %s.', $primary, $version, $released) : null,
    '',
    '**Checks.** The full Test All matrix runs on this branch, and again in the merge queue. Pull requests and the merge queue install `composer.lock`, so no other pull request tests these releases until this one merges.',
    is_string($runUrl) && $runUrl !== '' ? sprintf('Opened by %s.', $runUrl) : null,
], static fn (?string $line): bool => $line !== null));

$lock = (string) file_get_contents($lockPath);
copy($lockPath, $output . '/composer.lock');
file_put_contents($output . '/plan.json', json_encode([
    'changed' => true,
    'branch' => $branchPrefix . $version,
    'branch_prefix' => $branchPrefix,
    'title' => $title,
    'body' => $body,
    'lock_blob_sha' => sha1('blob ' . strlen($lock) . "\0" . $lock),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);

fwrite(STDOUT, $title . PHP_EOL);
