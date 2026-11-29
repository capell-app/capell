<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Models\ActivityBucket;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Sleep;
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
 * The lock is held by the database the activity is stored in, so every process and server using
 * that database shares it, whatever cache each one uses: a named lock on MySQL and MariaDB, an
 * advisory lock on PostgreSQL, and a lock on a file beside an SQLite database. Each is held on
 * its own connection or file handle and is let go when the process ends, so a process that dies
 * cannot block the work, and one still running keeps it however long it takes. A database that
 * offers no such lock is refused, as the work could not be kept apart there.
 */
final class ActivityMaintenanceLock
{
    public const string NAME = 'capell:activity:maintenance';

    /** How often a run waiting for the lock tries again, where the database cannot wait itself. */
    private const int RETRY_MICROSECONDS = 250_000;

    /** Set while this process holds the lock, so work started inside it refuses at once. */
    private static bool $held = false;

    public function __construct(
        private readonly int $waitSeconds = 15 * 60,
        private readonly ?ConnectionInterface $connection = null,
    ) {}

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
        // A named lock is held per connection, so the same process could take it twice.
        if (self::$held) {
            throw $this->busy(waited: false);
        }

        $release = $this->acquire($this->connection ?? new ActivityBucket()->getConnection());

        if (! $release instanceof Closure) {
            throw $this->busy(waited: $this->waitSeconds > 0);
        }

        self::$held = true;

        try {
            $result = $work();
        } finally {
            self::$held = false;
            $kept = $release();
        }

        throw_unless($kept, RuntimeException::class, 'The activity maintenance lock was lost while this run held it, as its database connection closed, so another rollup or prune may have run alongside it. Check the activity counts of the days it touched.');

        return $result;
    }

    /** @return (Closure(): bool)|null a release that says whether the lock was still held, or null when another run holds it */
    private function acquire(ConnectionInterface $connection): ?Closure
    {
        throw_unless($connection instanceof Connection, RuntimeException::class, 'The activity maintenance lock needs a database connection.');

        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $this->acquireNamed($connection),
            'pgsql' => $this->acquireAdvisory($connection),
            'sqlite' => $this->acquireFile($connection),
            default => throw new RuntimeException(sprintf('The activity rollup and prunes must run one at a time, which a %s database cannot guarantee, so nothing was changed.', $connection->getDriverName())),
        };
    }

    /** @return (Closure(): bool)|null */
    private function acquireNamed(Connection $connection): ?Closure
    {
        // The name is per server, so it carries the database it guards. At most 64 characters.
        $name = self::NAME . ':' . substr(hash('sha256', (string) $connection->getDatabaseName()), 0, 16);
        $lock = $this->ownConnection($connection);
        // The connection stays idle while the work runs, so the server must not close it first.
        $lock->statement('SET SESSION wait_timeout = 86400');

        if ((int) data_get($lock->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, $this->waitSeconds]), 'acquired') !== 1) {
            $lock->disconnect();

            return null;
        }

        return static function () use ($lock, $name): bool {
            $released = (int) data_get($lock->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]), 'released') === 1;
            $lock->disconnect();

            return $released;
        };
    }

    /** @return (Closure(): bool)|null */
    private function acquireAdvisory(Connection $connection): ?Closure
    {
        // Advisory locks are per database, keyed by a number.
        $key = crc32(self::NAME);
        $lock = $this->ownConnection($connection);

        if (! $this->retry(static fn (): bool => (bool) data_get($lock->selectOne('SELECT pg_try_advisory_lock(?) AS acquired', [$key]), 'acquired'))) {
            $lock->disconnect();

            return null;
        }

        return static function () use ($lock, $key): bool {
            $released = (bool) data_get($lock->selectOne('SELECT pg_advisory_unlock(?) AS released', [$key]), 'released');
            $lock->disconnect();

            return $released;
        };
    }

    /** @return (Closure(): bool)|null */
    private function acquireFile(Connection $connection): ?Closure
    {
        $database = (string) $connection->getConfig('database');

        // An in-memory database belongs to this process alone, so no other process can reach it.
        if ($database === '' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
            return static fn (): bool => true;
        }

        $handle = fopen($database . '.activity-maintenance.lock', 'c');

        throw_if($handle === false, RuntimeException::class, sprintf('The activity maintenance lock file beside %s could not be opened, so nothing was changed.', basename($database)));

        if (! $this->retry(static fn (): bool => flock($handle, LOCK_EX | LOCK_NB))) {
            fclose($handle);

            return null;
        }

        return static function () use ($handle): bool {
            flock($handle, LOCK_UN);
            fclose($handle);

            return true;
        };
    }

    /**
     * A connection of its own to the same database, so the lock is not lost when the work's
     * connection reconnects.
     */
    private function ownConnection(Connection $connection): Connection
    {
        return new ConnectionFactory(new Container)->make($connection->getConfig(), $connection->getName() . '-activity-maintenance-lock');
    }

    /** Tries until $attempt succeeds or the wait is over. */
    private function retry(Closure $attempt): bool
    {
        $until = hrtime(true) + $this->waitSeconds * 1_000_000_000;

        while (! $attempt()) {
            if (hrtime(true) >= $until) {
                return false;
            }

            Sleep::usleep(self::RETRY_MICROSECONDS);
        }

        return true;
    }

    private function busy(bool $waited): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Another activity rollup or prune is still running, so this one did not start. Nothing was changed. It runs again at its next scheduled time, or run it again once the other has finished.%s',
            $waited ? sprintf(' It waited %d seconds.', $this->waitSeconds) : '',
        ));
    }
}
