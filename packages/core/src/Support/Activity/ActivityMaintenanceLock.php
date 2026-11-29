<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * One lock for everything that reads the raw activity into the daily counts or removes rows
 * they depend on: the rollup with its source fold, the raw bucket and visitor-marker prunes and
 * the daily-count prune. A rollup checks that a day's raw rows are all held and then counts
 * them, and the prunes remove the raw rows of the days that are counted. Run side by side, a
 * prune could remove a day between that check and the count, and two folds could count the same
 * arrivals twice. Each command takes this lock for its whole run, whether the scheduler or a
 * person starts it, so they run one after another.
 *
 * The lock is a cache lock, so it is shared by every server only when the cache store is, as
 * the scheduled tasks' `onOneServer()` already requires.
 */
final readonly class ActivityMaintenanceLock
{
    public const string NAME = 'capell:activity:maintenance';

    /** How long a lock is held at most, so a process that died cannot block the work for good. */
    public const int HOLD_SECONDS = 3 * 60 * 60;

    public function __construct(private int $waitSeconds = 15 * 60) {}

    /**
     * Runs the work while holding the lock, waiting for another run to finish first.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        try {
            return Cache::lock(self::NAME, self::HOLD_SECONDS)->block($this->waitSeconds, $work);
        } catch (LockTimeoutException) {
            throw new RuntimeException(sprintf(
                'Another activity rollup or prune is still running, so this one did not start. Nothing was changed. It runs again at its next scheduled time, or run it again once the other has finished.%s',
                $this->waitSeconds > 0 ? sprintf(' It waited %d seconds.', $this->waitSeconds) : '',
            ));
        }
    }
}
