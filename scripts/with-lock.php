<?php

declare(strict_types=1);

/**
 * Cross-checkout advisory lock for expensive verification stages.
 *
 * Several Capell repos are worked on concurrently from multiple git worktrees
 * (see `git worktree list`). PHPStan and the Pest suite each saturate the host
 * on their own; two sessions running them at once do not merely halve each
 * other's throughput, they push individual workers past their timeouts so the
 * run is killed having analyzed nothing. Serialising is strictly faster than
 * contending.
 *
 * `flock(1)` is unavailable on macOS hosts, and these commands run both on the
 * host and inside the Linux containers, so the lock is implemented with PHP's
 * flock() -- present everywhere PHP is.
 *
 * Usage:
 *   php scripts/with-lock.php <lock-name> -- <command> [args...]
 *
 * Named stage locks share one temporary filesystem. CAPELL_NO_LOCK=1 bypasses
 * those stage locks. The capell-release-verification name instead takes a shared
 * lease on the Python release gate; CAPELL_NO_RELEASE_LOCK=1 explicitly bypasses
 * that lease for a focused diagnostic. Only a matching live release owner can
 * run nested lanes while the gate is exclusively held.
 *
 * Exit code is the wrapped command's exit code, so callers see through it.
 */
// Use PHP's CLI vector: this wrapper runs before Composer installs an autoloader.
$arguments = $argv;
array_shift($arguments);

$separator = array_search('--', $arguments, true);

if ($separator === false || $separator === 0) {
    fwrite(STDERR, "usage: php scripts/with-lock.php <lock-name> -- <command> [args...]\n");
    exit(2);
}

$name = $arguments[0];
$command = array_slice($arguments, $separator + 1);

if ($command === []) {
    fwrite(STDERR, "with-lock: no command given\n");
    exit(2);
}

require_once __DIR__ . '/heavy-admission.php';

// Stage commands queue in the host-wide heavy pool: weight 2 for static
// analysis, 3 (three of the five default slots) for everything else behind the release lease.
// CAPELL_HEAVY_WEIGHT lowers it for a focused run. A run already admitted by
// run-preflight.php inherits its slot and does not wait again.
$heavyWeight = getenv('CAPELL_HEAVY_WEIGHT');
$heavyWeight = is_string($heavyWeight) && preg_match('/\A[1-3]\z/', $heavyWeight) === 1
    ? (int) $heavyWeight
    : (str_starts_with($arguments[0], 'capell-static') ? 2 : 3);

/**
 * Every process below $root, children before their parents.
 *
 * @return list<int>
 */
$descendants = static function (int $root): array {
    $table = shell_exec('ps -axo pid=,ppid= 2>/dev/null');
    $children = [];

    foreach (is_string($table) ? explode("\n", trim($table)) : [] as $line) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $match) === 1) {
            $children[(int) $match[2]][] = (int) $match[1];
        }
    }

    $found = [];
    $queue = [$root];

    while ($queue !== []) {
        $pid = array_shift($queue);

        foreach ($children[$pid] ?? [] as $child) {
            $found[] = $child;
            $queue[] = $child;
        }
    }

    return array_reverse($found);
};

/**
 * Run a shared holder of the release gate, ending it as soon as a release, attestation or site deploy announces that
 * it is waiting for the exclusive gate. A new run already queues behind such a writer; without this, a run that
 * started first (a pull request's tests receipt, which takes over an hour for the full suite) kept the gate and
 * held the release up behind it. The run ends with exit 75, the code the heavy queue already reads as "try again".
 */
$runYielding = static function (string $commandLine, string $lockFile) use ($descendants): int {
    $process = proc_open($commandLine, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

    if (! is_resource($process)) {
        fwrite(STDERR, "with-lock: cannot start the command\n");

        return 127;
    }

    $interval = (int) (getenv('CAPELL_RELEASE_YIELD_POLL_SECONDS') ?: 1);

    $checked = microtime(true);

    while (true) {
        $status = proc_get_status($process);

        if (! $status['running']) {
            $code = proc_close($process);

            // proc_close reports -1 once the status was already read.
            return $status['exitcode'] >= 0 ? $status['exitcode'] : $code;
        }

        // The command's exit is noticed within a tenth of a second; the writer markers are read once per interval.
        if (microtime(true) - $checked >= max(1, $interval) && ($checked = microtime(true)) && capellReleaseWriterWaiting($lockFile)) {
            fwrite(STDERR, "A release or site deploy is waiting for the host gate, so this run ends to let it start. Run it again once that release has finished.\n");

            // Remember every process below the command now: once the command itself has exited its children are
            // re-parented to pid 1 and can no longer be found from it, yet a child that handles SIGTERM may outlive it.
            $tree = $descendants($status['pid']);

            foreach ([...$tree, $status['pid']] as $pid) {
                posix_kill($pid, 15);
            }

            for ($waited = 0; $waited < 10 && proc_get_status($process)['running']; $waited++) {
                sleep(1);
            }

            $rootRunning = proc_get_status($process)['running'];
            $survivors = array_values(array_unique([...$tree, ...($rootRunning ? $descendants($status['pid']) : [])]));

            // The command's own pid is signalled only while it is still unreaped, so a reused pid is never hit.
            foreach ($rootRunning ? [...$survivors, $status['pid']] : $survivors as $pid) {
                posix_kill($pid, 9);
            }

            proc_close($process);

            return 75;
        }

        usleep(100_000);
    }
};

$runCommand = static function (array $command, ?string $yieldLock = null) use ($heavyWeight, $arguments, $runYielding): int {
    if ($command[0] === 'php') {
        $command[0] = PHP_BINARY;
    }

    // The stages this wraps are interactive-ish (progress bars, coloured
    // output); passthru keeps them attached to the real terminal.
    if (preg_match('/\A[A-Za-z_]\w*=.*/', $command[0]) === 1) {
        array_unshift($command, 'env');
    }

    // The heavy queue admits bounded hook work into its light lane by label; the lock name stays shared.
    $heavyLabel = getenv('CAPELL_HEAVY_LABEL');
    $command = capellHeavyCommand($command, $heavyWeight, is_string($heavyLabel) && $heavyLabel !== '' ? $heavyLabel : $arguments[0]);

    $quoted = implode(' ', array_map(escapeshellarg(...), $command));

    if ($yieldLock !== null) {
        return $runYielding($quoted, $yieldLock);
    }

    passthru($quoted, $status);

    return $status;
};

$releaseGate = $name === 'capell-release-verification';

if (($releaseGate && getenv('CAPELL_NO_RELEASE_LOCK') === '1') || (! $releaseGate && getenv('CAPELL_NO_LOCK') === '1')) {
    exit($runCommand($command));
}

if ($releaseGate) {
    $configured = getenv('CAPELL_RELEASE_VERIFICATION_LOCK_PATH');
    $lockFile = is_string($configured) && $configured !== ''
        ? $configured
        : sys_get_temp_dir() . '/capell-release-verification.lock';

    if (! str_starts_with($lockFile, '/')) {
        throw new RuntimeException('Release verification lock requires an absolute path.');
    }

    require_once __DIR__ . '/release-gate-writer.php';

    // A release, attestation or site deploy waiting for the exclusive gate announces itself; new runs queue
    // behind it so a stream of test runs cannot starve it. A run started by a holder of the gate never queues:
    // the writer is waiting for that very holder. The release that owns the gate runs its own lanes.
    $releaseOwner = getenv('CAPELL_RELEASE_VERIFICATION_OWNER');
    $releaseOwner = is_string($releaseOwner) && preg_match('/\A[a-f0-9]{32}\z/', $releaseOwner) === 1;

    if (getenv(CAPELL_RELEASE_GATE_HELD) !== '1' && ! $releaseOwner && capellReleaseWriterWaiting($lockFile)) {
        if (is_string(getenv('HEAVY_SLOT_OWNER')) && getenv('HEAVY_SLOT_OWNER') !== '') {
            fwrite(STDERR, "A release or site deploy is queued for the host gate. Refusing to wait for it inside a heavy admission, which would hold its slots idle; run this again once it ends.\n");

            exit(75);
        }

        fwrite(STDERR, "Waiting for a release or site deploy that is queued for the host gate.\n");

        while (capellReleaseWriterWaiting($lockFile)) {
            usleep(1_000_000);
        }
    }

    $handle = fopen($lockFile, 'c+');

    if ($handle === false) {
        throw new RuntimeException('Cannot open release verification lock; refusing to run without it.');
    }

    $nested = false;

    try {
        if (! flock($handle, LOCK_SH | LOCK_NB)) {
            // Only the current exclusive owner can launch nested release lanes.
            // A stage-lock opt-out or a stale/different token cannot bypass it.
            $record = json_decode((string) stream_get_contents($handle), true);
            $owner = getenv('CAPELL_RELEASE_VERIFICATION_OWNER');
            $nested = is_string($owner) && preg_match('/\A[a-f0-9]{32}\z/', $owner) === 1
                && is_array($record) && ($record['schema'] ?? null) === 1
                && is_int($record['pid'] ?? null) && $record['pid'] > 1
                && function_exists('posix_kill') && posix_kill($record['pid'], 0)
                && is_string($record['owner'] ?? null) && hash_equals($record['owner'], $owner);

            if (! $nested && is_string(getenv('HEAVY_SLOT_OWNER')) && getenv('HEAVY_SLOT_OWNER') !== '') {
                // Work the heavy queue has admitted holds host slots. Waiting here
                // for a whole release verification would keep them idle for hours
                // and starve every job queued behind it, so refuse and say why.
                $holder = is_array($record) && is_int($record['pid'] ?? null) ? ' (pid ' . $record['pid'] . ')' : '';
                fwrite(STDERR, "Full release verification{$holder} holds the host gate. Refusing to wait for it inside a heavy admission, which would hold its slots idle; run this again once that verification ends.\n");

                exit(75);
            }

            if (! $nested) {
                fwrite(STDERR, "Waiting for full release verification to release the host gate.\n");

                if (! flock($handle, LOCK_SH)) {
                    throw new RuntimeException('Cannot acquire release verification lock.');
                }
            }
        }

        // The run that owns the gate, and the lanes it starts, never yield: the writer waits on their own holder.
        $yields = getenv(CAPELL_RELEASE_GATE_HELD) !== '1' && ! $releaseOwner && ! $nested && function_exists('posix_kill');

        // Runs this one starts hold the gate through it, so they never queue behind a writer waiting for it.
        putenv(CAPELL_RELEASE_GATE_HELD . '=1');
        $status = $runCommand($command, $yields ? $lockFile : null);
    } finally {
        // Shared holders must never overwrite the exclusive owner's record.
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    exit($status);
}

// A stage lock is only ever taken inside a heavy admission: the slot first, then the lock.
// Taking the lock first and then queueing for a slot deadlocked on 10 December: a Core run held
// capell-static while it waited eighth in the queue, and the hooks holding the slots it needed
// sat idle waiting for that lock. So queue now, and take the lock in the admitted re-run.
$selfCommand = [PHP_BINARY, __FILE__, ...$arguments];
$heavyLabel = getenv('CAPELL_HEAVY_LABEL');
$admission = capellHeavyCommand($selfCommand, $heavyWeight, is_string($heavyLabel) && $heavyLabel !== '' ? $heavyLabel : $name);

if ($admission !== $selfCommand) {
    putenv('CAPELL_HEAVY_ADMITTED=1');
    passthru(implode(' ', array_map(escapeshellarg(...), $admission)), $status);

    exit($status);
}

$lockDir = sys_get_temp_dir() . '/capell-locks';

if (! is_dir($lockDir) && ! @mkdir($lockDir, 0o777, true) && ! is_dir($lockDir)) {
    // A lock we cannot take is not a reason to refuse to work; degrade to
    // unserialized (the previous behaviour) rather than blocking the run.
    fwrite(STDERR, "with-lock: cannot create {$lockDir}, running without a lock\n");

    exit($runCommand($command));
}

// Admitted work is already bounded host-wide by the heavy queue, and light-lane hook work
// by its own two-slot pool. A host-wide lock on top would only hold admitted slots idle
// behind another checkout's analysis, so it serialises within its own checkout, which still
// keeps that checkout's PHPStan cache to one writer. Without a queue (no guard, or the guard
// switched off) the lock stays host-wide.
$admitted = getenv('CAPELL_HEAVY_ADMITTED') === '1'
    || (is_string(getenv('HEAVY_SLOT_OWNER')) && getenv('HEAVY_SLOT_OWNER') !== '');
$lockName = $admitted || getenv('HEAVY_LANE') === 'light'
    ? $name . '-' . substr(sha1((string) realpath((string) getcwd())), 0, 12)
    : $name;
$lockFile = $lockDir . '/' . preg_replace('/[^a-z0-9._-]/i', '-', $lockName) . '.lock';
// 'c+' rather than 'c': we read the holder's identity back out of the file to
// report who we are waiting for, and 'c' opens write-only.
$handle = @fopen($lockFile, 'c+');

if ($handle === false) {
    fwrite(STDERR, "with-lock: cannot open {$lockFile}, running without a lock\n");

    exit($runCommand($command));
}

if (! flock($handle, LOCK_EX | LOCK_NB)) {
    // Say who we are waiting for. A silent stall here is indistinguishable
    // from a hang, which is exactly the confusion this script exists to end.
    $holder = trim((string) fread($handle, 4096));

    fwrite(STDERR, sprintf(
        "⏳ waiting for the '%s' lock%s\n",
        $name,
        $holder !== '' ? sprintf(' (held by %s)', $holder) : '',
    ));

    flock($handle, LOCK_EX);
}

// One PHPStan at a time on the host, whichever checkout it is in. Only an admitted run takes this lock,
// always after its slots and never in a queue again, so its holder cannot be waiting for a slot. The
// queue's own directory names it, so runs in containers, which cannot see that directory, skip it.
// Commit hooks (the light lane) check a few staged files under a short deadline and skip it too.
if ($name === 'capell-static' && $admitted && getenv('HEAVY_LANE') !== 'light') {
    $owner = json_decode((string) getenv('HEAVY_SLOT_OWNER'), true);
    $pool = is_array($owner) && is_string($owner['root'] ?? null) ? $owner['root'] : '';
    $phpstanHandle = $pool !== '' && is_dir($pool) ? @fopen($pool . '/.phpstan.lock', 'c') : false;

    if ($phpstanHandle !== false && ! flock($phpstanHandle, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "with-lock: waiting for another checkout's PHPStan to end (one runs at a time)\n");
        flock($phpstanHandle, LOCK_EX);
    }
}

ftruncate($handle, 0);
rewind($handle);
fwrite($handle, sprintf('pid %d in %s', getmypid(), getcwd()));
fflush($handle);

try {
    $status = $runCommand($command);
} finally {
    ftruncate($handle, 0);
    flock($handle, LOCK_UN);
    fclose($handle);
}

exit($status);
