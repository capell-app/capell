<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Exceptions\UnsupportedDatabaseDriver;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\QueryDialects\SessionLockStatements;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Sleep;
use PDO;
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
        private readonly ?DatabasePlatformRegistry $platforms = null,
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
     * Whether this database can say whether the lock is held. One that cannot also refuses every
     * run, as it offers no lock to keep them apart.
     */
    public function canTellWhetherHeld(): bool
    {
        return $this->family($this->connection()) instanceof DatabaseFamily;
    }

    /**
     * How long another process, or this one, has held the lock, in seconds, or null when no one
     * holds it or the database cannot say.
     */
    public function heldForSeconds(): ?int
    {
        $connection = $this->connection();
        $seconds = match ($this->family($connection)) {
            // The lock's own connection runs nothing once it holds the lock, so its idle time is
            // how long it has held it.
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => data_get($connection->selectOne(SessionLockStatements::MYSQL_HOLDER_IDLE_SECONDS, [$this->lockName($connection)], useReadPdo: false), 'seconds'),
            // The lock's own connection opens just to hold it.
            DatabaseFamily::PostgreSql => data_get($connection->selectOne(
                SessionLockStatements::POSTGRES_HOLDER_SECONDS,
                [crc32(self::NAME)],
                useReadPdo: false,
            ), 'seconds'),
            DatabaseFamily::Sqlite => $this->fileHeldForSeconds($connection),
            null => null,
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
        foreach ($connection->select(SessionLockStatements::SQLITE_DATABASE_FILES) as $database) {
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
        // The database manager builds a connection from one write server it picks at random and
        // keeps no list of the others, so two runs could each pick a different one. The settings
        // as configured are checked as well.
        $name = $connection->getName();
        $configured = is_string($name) && $name !== '' ? config('database.connections.' . $name) : null;

        if (is_array($configured)) {
            /** @var array<string, mixed> $configured */
            $this->narrow($configured);
        }

        /** @var array<string, mixed> $config */
        $config = $connection->getConfig();
        $config = $this->narrow($config);

        // PHP hands a persistent connection to every connection with the same settings, so the
        // lock would share the work's session and be lost when the work reconnects.
        if (is_array($config['options'] ?? null)) {
            unset($config['options'][PDO::ATTR_PERSISTENT]);
        }

        return $config;
    }

    /**
     * Connection settings narrowed to the one server written to, refusing settings that could let
     * two runs each hold a lock.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function narrow(array $config): array
    {
        $except = ['read', 'write', 'sticky'];

        // Only PostgreSQL connections declare a pooler and its direct endpoint.
        $direct = $config['direct'] ?? null;

        if (is_array($direct) && $direct !== []) {
            // A transaction pooler hands each statement to any server session, so a session lock
            // is taken on the direct endpoint, past the pooler.
            $config = array_merge($config, $this->single($direct, 'direct endpoints'));
            $except = [...$except, 'direct', 'pooled', 'connect_via_database', 'connect_via_port'];
        } elseif (($config['pooled'] ?? false) === true) {
            throw new RuntimeException('The activity rollup and prunes must run one at a time, which a lock taken through a transaction pooler such as PgBouncer cannot guarantee. Nothing was changed. Give the database connection a direct endpoint.');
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
        // Settings that could let two runs each hold a lock are refused before anything connects.
        $config = $this->lockConfig($connection);

        return match ($this->family($connection)) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => $this->acquireNamed($connection, $config),
            DatabaseFamily::PostgreSql => $this->acquireAdvisory($connection, $config),
            DatabaseFamily::Sqlite => $this->acquireFile($connection),
            null => throw new RuntimeException('The activity rollup and prunes must run one at a time, which this database cannot guarantee, so nothing was changed.'),
        };
    }

    /** The connection's database family, or null for a database Capell has no platform for. */
    private function family(Connection $connection): ?DatabaseFamily
    {
        try {
            return ($this->platforms ?? resolve(DatabasePlatformRegistry::class))->for($connection)->family();
        } catch (UnsupportedDatabaseDriver) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: Closure(): bool, 1: Closure(): bool}|null
     */
    private function acquireNamed(Connection $connection, array $config): ?array
    {
        $name = $this->lockName($connection);
        $lock = $this->ownConnection($connection, $config);
        // The connection stays idle while the work runs, so the server must not close it first.
        // The lock lives exactly as long as this session.
        $lock->statement(SessionLockStatements::MYSQL_KEEP_IDLE_SESSION);

        if ((int) data_get($lock->selectOne(SessionLockStatements::MYSQL_ACQUIRE, [$name, $this->waitSeconds], useReadPdo: false), 'acquired') !== 1) {
            $lock->disconnect();

            return null;
        }

        $holder = (int) data_get($lock->selectOne(SessionLockStatements::MYSQL_SESSION_ID, useReadPdo: false), 'id');

        return [
            static function () use ($lock, $name): bool {
                try {
                    return (int) data_get($lock->selectOne(SessionLockStatements::MYSQL_RELEASE, [$name], useReadPdo: false), 'released') === 1;
                } finally {
                    $lock->disconnect();
                }
            },
            // Asked on the work's connection, so the lock's connection stays idle and its idle
            // time says how long it has held the lock.
            static function () use ($connection, $name, $holder): bool {
                try {
                    return (int) data_get($connection->selectOne(SessionLockStatements::MYSQL_HOLDER, [$name], useReadPdo: false), 'holder') === $holder;
                } catch (Throwable) {
                    return false;
                }
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: Closure(): bool, 1: Closure(): bool}|null
     */
    private function acquireAdvisory(Connection $connection, array $config): ?array
    {
        // Advisory locks are per database, keyed by a number.
        $key = crc32(self::NAME);
        $lock = $this->ownConnection($connection, $config);

        if (! $this->retry(static fn (): bool => (bool) data_get($lock->selectOne(SessionLockStatements::POSTGRES_TRY_ACQUIRE, [$key], useReadPdo: false), 'acquired'))) {
            $lock->disconnect();

            return null;
        }

        return [
            static function () use ($lock, $key): bool {
                try {
                    return (bool) data_get($lock->selectOne(SessionLockStatements::POSTGRES_RELEASE, [$key], useReadPdo: false), 'released');
                } finally {
                    $lock->disconnect();
                }
            },
            static function () use ($lock, $key): bool {
                try {
                    return (bool) data_get($lock->selectOne(
                        SessionLockStatements::POSTGRES_HELD,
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
     *
     * @param  array<string, mixed>  $config  the work's settings narrowed by lockConfig()
     */
    private function ownConnection(Connection $connection, array $config): Connection
    {
        return new ConnectionFactory(new Container)->make($config, $connection->getName() . '-activity-maintenance-lock');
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
