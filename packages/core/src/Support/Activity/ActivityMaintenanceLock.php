<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Models\ActivityBucket;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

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
 * offers no such lock is refused, as the work could not be kept apart there, and so is a lock
 * that could not keep it apart: one taken through a transaction pooler such as PgBouncer, or on a
 * connection that lists several servers to write to. On a Galera cluster each node keeps its own
 * locks, so every run must reach the same node, as through a single-writer proxy.
 *
 * Every removal checks first that the lock is still held, so a run whose lock connection was
 * closed stops before it removes anything more. The operations health check reports a lock held
 * for longer than a night's work takes, as a run that hangs keeps the others waiting.
 */
final class ActivityMaintenanceLock
{
    public const string NAME = 'capell:activity:maintenance';

    private const string LOCK_FILE_SUFFIX = '.activity-maintenance.lock';

    /** How often a run waiting for the lock tries again, where the database cannot wait itself. */
    private const int RETRY_MICROSECONDS = 250_000;

    private const string LOST = 'The activity maintenance lock was lost while this run held it, as its database connection closed, so another rollup or prune may have run alongside it. Check the activity counts of the days it touched.';

    /**
     * Set while this process holds the lock: says whether it is still held. Work started inside
     * it refuses at once.
     *
     * @var (Closure(): bool)|null
     */
    private static ?Closure $stillHeld = null;

    public function __construct(
        private readonly int $waitSeconds = 15 * 60,
        private readonly ?ConnectionInterface $connection = null,
    ) {}

    /**
     * Stops a run that no longer holds the lock before it removes anything more. Each removal of
     * raw activity or daily counts calls it first. Outside a run there is no lock to lose.
     */
    public static function assertStillHeld(): void
    {
        throw_if(self::$stillHeld instanceof Closure && ! (self::$stillHeld)(), RuntimeException::class, 'The activity maintenance lock was lost, as its database connection closed, so this run stopped before removing anything more: another rollup or prune may be running alongside it. It runs again at its next scheduled time.');
    }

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
        if (self::$stillHeld instanceof Closure) {
            throw $this->busy(waited: false);
        }

        $lock = $this->acquire($this->connection());

        if ($lock === null) {
            throw $this->busy(waited: $this->waitSeconds > 0);
        }

        [$release, $stillHeld] = $lock;
        self::$stillHeld = $stillHeld;

        try {
            $result = $work();
        } catch (Throwable $throwable) {
            self::$stillHeld = null;

            // The work's own error is kept, under the lost lock when that is why it failed.
            throw $this->release($release) === true ? $throwable : new RuntimeException(self::LOST, 0, $throwable);
        }

        self::$stillHeld = null;
        $released = $this->release($release);

        throw_if($released !== true, RuntimeException::class, self::LOST, 0, $released === false ? null : $released);

        return $result;
    }

    /**
     * How long another process, or this one, has held the lock, in seconds, or null when no one
     * holds it or the database cannot say.
     */
    public function heldForSeconds(): ?int
    {
        $connection = $this->connection();
        $seconds = match ($connection->getDriverName()) {
            // The lock's own connection runs nothing once it holds the lock, so its idle time is
            // how long it has held it.
            'mysql', 'mariadb' => data_get($connection->selectOne('SELECT p.TIME AS seconds FROM information_schema.PROCESSLIST p WHERE p.ID = IS_USED_LOCK(?)', [$this->lockName($connection)], useReadPdo: false), 'seconds'),
            // The lock's own connection opens just to hold it.
            'pgsql' => data_get($connection->selectOne(
                "SELECT CAST(EXTRACT(EPOCH FROM now() - a.backend_start) AS integer) AS seconds FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE l.locktype = 'advisory' AND l.classid = 0 AND l.objid = ? AND l.objsubid = 1 AND l.granted",
                [crc32(self::NAME)],
                useReadPdo: false,
            ), 'seconds'),
            'sqlite' => $this->fileHeldForSeconds($connection),
            default => null,
        };

        return is_numeric($seconds) ? (int) $seconds : null;
    }

    /**
     * Lets go of the lock: true once it is let go, false when it was no longer held, or what
     * went wrong reaching the database.
     *
     * @param  Closure(): bool  $release
     */
    private function release(Closure $release): bool|Throwable
    {
        try {
            return $release();
        } catch (Throwable $throwable) {
            return $throwable;
        }
    }

    private function lockName(Connection $connection): string
    {
        // The name is per server, so it carries the database it guards. At most 64 characters.
        return self::NAME . ':' . substr(hash('sha256', (string) $connection->getDatabaseName()), 0, 16);
    }

    /**
     * The lock file beside the database file the connection has open, or null for an in-memory
     * database. SQLite reports the file it opened, so a relative path, a `file:` URI and the
     * application's base path resolve as they did when the database was opened.
     */
    private function lockFile(Connection $connection): ?string
    {
        foreach ($connection->select('PRAGMA database_list') as $database) {
            if (data_get($database, 'name') === 'main') {
                $file = (string) data_get($database, 'file');

                return $file === '' ? null : $file . self::LOCK_FILE_SUFFIX;
            }
        }

        return null;
    }

    /**
     * The work's connection settings, narrowed to the one server it writes to.
     *
     * @return array<string, mixed>
     */
    private function lockConfig(Connection $connection): array
    {
        /** @var array<string, mixed> $config */
        $config = $connection->getConfig();
        $except = ['read', 'write', 'sticky'];

        if ($connection->getDriverName() === 'pgsql') {
            $direct = $config['direct'] ?? null;

            if (is_array($direct) && $direct !== []) {
                // A transaction pooler hands each statement to any server session, so a session
                // lock is taken on the direct endpoint, past the pooler.
                $config = array_merge($config, $this->single($direct, 'direct endpoints'));
                $except = [...$except, 'direct', 'pooled', 'connect_via_database', 'connect_via_port'];
            } elseif (($config['pooled'] ?? false) === true) {
                throw new RuntimeException('The activity rollup and prunes must run one at a time, which a lock taken through a transaction pooler such as PgBouncer cannot guarantee. Nothing was changed. Give the database connection a direct endpoint.');
            }
        }

        $write = $config['write'] ?? null;

        if (is_array($write) && $write !== []) {
            $config = array_merge($config, $this->single($write, 'write servers'));
        }

        $config = array_diff_key($config, array_flip($except));
        $hosts = $config['host'] ?? null;

        // Each server keeps its own locks, so with several to write to, two runs could each hold
        // one. On a Galera cluster every run must reach the same node, as through a single-writer
        // proxy.
        if (is_array($hosts)) {
            $config['host'] = $this->single($hosts, 'hosts');
        }

        return $config;
    }

    /**
     * The one entry of a list of servers, or the settings given for just one.
     *
     * @param  array<mixed>  $servers
     */
    private function single(array $servers, string $what): mixed
    {
        if (! array_is_list($servers)) {
            return $servers;
        }

        throw_if(count($servers) !== 1, RuntimeException::class, sprintf('The activity rollup and prunes must run one at a time, which a lock cannot guarantee when the database connection lists several %s: each server keeps its own locks. Nothing was changed. Point the connection at one server.', $what));

        return $servers[0];
    }

    private function connection(): Connection
    {
        $connection = $this->connection ?? new ActivityBucket()->getConnection();

        throw_unless($connection instanceof Connection, RuntimeException::class, 'The activity maintenance lock needs a database connection.');

        return $connection;
    }

    /**
     * A release that says whether the lock was still held, and a check of whether it still is,
     * or null when another run holds it.
     *
     * @return array{0: Closure(): bool, 1: Closure(): bool}|null
     */
    private function acquire(Connection $connection): ?array
    {
        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $this->acquireNamed($connection),
            'pgsql' => $this->acquireAdvisory($connection),
            'sqlite' => $this->acquireFile($connection),
            default => throw new RuntimeException(sprintf('The activity rollup and prunes must run one at a time, which a %s database cannot guarantee, so nothing was changed.', $connection->getDriverName())),
        };
    }

    /** @return array{0: Closure(): bool, 1: Closure(): bool}|null */
    private function acquireNamed(Connection $connection): ?array
    {
        $name = $this->lockName($connection);
        $lock = $this->ownConnection($connection);
        // The connection stays idle while the work runs, so the server must not close it first.
        // The lock lives exactly as long as this session.
        $lock->statement('SET SESSION wait_timeout = 86400');

        if ((int) data_get($lock->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, $this->waitSeconds], useReadPdo: false), 'acquired') !== 1) {
            $lock->disconnect();

            return null;
        }

        $holder = (int) data_get($lock->selectOne('SELECT CONNECTION_ID() AS id', useReadPdo: false), 'id');

        return [
            static function () use ($lock, $name): bool {
                try {
                    return (int) data_get($lock->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], useReadPdo: false), 'released') === 1;
                } finally {
                    $lock->disconnect();
                }
            },
            // Asked on the work's connection, so the lock's connection stays idle and its idle
            // time says how long it has held the lock.
            static function () use ($connection, $name, $holder): bool {
                try {
                    return (int) data_get($connection->selectOne('SELECT IS_USED_LOCK(?) AS holder', [$name], useReadPdo: false), 'holder') === $holder;
                } catch (Throwable) {
                    return false;
                }
            },
        ];
    }

    /** @return array{0: Closure(): bool, 1: Closure(): bool}|null */
    private function acquireAdvisory(Connection $connection): ?array
    {
        // Advisory locks are per database, keyed by a number.
        $key = crc32(self::NAME);
        $lock = $this->ownConnection($connection);

        if (! $this->retry(static fn (): bool => (bool) data_get($lock->selectOne('SELECT pg_try_advisory_lock(?) AS acquired', [$key], useReadPdo: false), 'acquired'))) {
            $lock->disconnect();

            return null;
        }

        return [
            static function () use ($lock, $key): bool {
                try {
                    return (bool) data_get($lock->selectOne('SELECT pg_advisory_unlock(?) AS released', [$key], useReadPdo: false), 'released');
                } finally {
                    $lock->disconnect();
                }
            },
            static function () use ($lock, $key): bool {
                try {
                    return (bool) data_get($lock->selectOne(
                        "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND classid = 0 AND objid = ? AND objsubid = 1 AND pid = pg_backend_pid() AND granted) AS held",
                        [$key],
                        useReadPdo: false,
                    ), 'held');
                } catch (Throwable) {
                    return false;
                }
            },
        ];
    }

    /** @return array{0: Closure(): bool, 1: Closure(): bool}|null */
    private function acquireFile(Connection $connection): ?array
    {
        $path = $this->lockFile($connection);

        // An in-memory database belongs to this process alone, so no other process can reach it.
        if ($path === null) {
            return [static fn (): bool => true, static fn (): bool => true];
        }

        $created = ! file_exists($path);
        $handle = fopen($path, 'c+');

        throw_if($handle === false, RuntimeException::class, sprintf('The activity maintenance lock file %s could not be opened, so nothing was changed.', basename($path)));

        // Whoever runs the work next, the scheduler or a person, can open the file as they can
        // the database, whatever this process's umask.
        if ($created) {
            $mode = fileperms(substr($path, 0, -strlen(self::LOCK_FILE_SUFFIX)));
            chmod($path, $mode === false ? 0664 : $mode & 0666);
        }

        if (! $this->retry(static fn (): bool => flock($handle, LOCK_EX | LOCK_NB))) {
            fclose($handle);

            return null;
        }

        // When it was taken, for the operations health check.
        ftruncate($handle, 0);
        fwrite($handle, (string) CarbonImmutable::now('UTC')->getTimestamp());
        fflush($handle);

        return [
            static function () use ($handle): bool {
                flock($handle, LOCK_UN);
                fclose($handle);

                return true;
            },
            static fn (): bool => true,
        ];
    }

    private function fileHeldForSeconds(Connection $connection): ?int
    {
        $path = $this->lockFile($connection);

        if ($path === null || ! file_exists($path)) {
            return null;
        }

        $handle = fopen($path, 'r');

        if ($handle === false) {
            return null;
        }

        try {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                return null;
            }

            $since = trim((string) stream_get_contents($handle));

            return ctype_digit($since) ? max(0, CarbonImmutable::now('UTC')->getTimestamp() - (int) $since) : null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * A connection of its own to the same database, so the lock is not lost when the work's
     * connection reconnects. It reaches the server the work writes to, never a read replica, as
     * a lock taken on a replica keeps nothing apart.
     */
    private function ownConnection(Connection $connection): Connection
    {
        return new ConnectionFactory(new Container)->make($this->lockConfig($connection), $connection->getName() . '-activity-maintenance-lock');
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
