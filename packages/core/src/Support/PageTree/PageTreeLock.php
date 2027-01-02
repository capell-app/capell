<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageTree;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Exceptions\UnsupportedDatabaseDriver;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\QueryDialects\LockWaitStatements;
use Capell\Core\Support\TableName;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;
use Throwable;
use WeakMap;

/**
 * Lets one change to the page tree happen at a time.
 *
 * The pages of every site are numbered in one tree, and a change reads the numbers before it writes them.
 * Two changes that read the same numbers put two pages in the same place, so each change waits here until
 * the one before it has been committed or rolled back. A row lock is used because every supported database
 * lets go of it at exactly that moment, even when the caller's own transaction is the outer one.
 *
 * Saving a page without moving it never comes here.
 */
final class PageTreeLock
{
    /** How long a change waits for the one before it, before the person is asked to try again. */
    public const int WAIT_SECONDS = 10;

    /**
     * A row of its own in the lock table every install already has, so the lock works from the first
     * request after a deploy, before any migration has run. Row 1 is the site domain lock.
     */
    private const int LOCK_ID = 2;

    private const string LOCK_TABLE = 'site_domain_claim_locks';

    /** @var WeakMap<Connection, true>|null */
    private static ?WeakMap $held = null;

    /**
     * Read the tree and write to it only inside the operation: the numbers may change up to that moment.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     *
     * @throws PageTreeBusyException
     */
    public static function run(Connection $connection, Closure $operation): mixed
    {
        if (self::isHeld($connection)) {
            return $connection->transaction($operation);
        }

        $nested = $connection->transactionLevel() > 0;
        $previousWait = self::shortenWait($connection);

        try {
            return $connection->transaction(static function () use ($connection, $operation): mixed {
                // Writing the row takes the lock on SQLite too, where FOR UPDATE is ignored, and adds the
                // row the first time without the shared lock that would make two first callers deadlock.
                $connection->table(TableName::resolve(self::LOCK_TABLE))->upsert([['id' => self::LOCK_ID]], ['id'], ['id']);
                self::held()->offsetSet($connection, true);

                return $operation();
            });
        } catch (QueryException|DeadlockException $exception) {
            throw self::shouldTryAgain($exception, $nested) ? new PageTreeBusyException($exception) : $exception;
        } finally {
            self::held()->offsetUnset($connection);
            self::restoreWait($connection, $previousWait);
        }
    }

    /**
     * Wait for the database before a transaction that has just begun reads anything. SQLite has one writer at a time, and
     * refuses at once, without waiting, when a transaction that has read something wants to write while another writes.
     *
     * @throws PageTreeBusyException
     */
    public static function waitToBegin(Connection $connection): void
    {
        if ($connection->transactionLevel() === 1 && self::isSqlite($connection)) {
            self::waitForSqlite($connection, 'COMMIT', 'BEGIN IMMEDIATE TRANSACTION');
        }
    }

    /**
     * The same wait before a change that needs no transaction. The other databases wait by themselves.
     *
     * @throws PageTreeBusyException
     */
    public static function waitUntilFree(Connection $connection): void
    {
        if ($connection->transactionLevel() === 0 && self::isSqlite($connection)) {
            self::waitForSqlite($connection, 'BEGIN IMMEDIATE TRANSACTION', 'ROLLBACK');
        }
    }

    /** Whether the change in progress on this connection is the one whose turn it is. */
    public static function isHeld(Connection $connection): bool
    {
        return self::held()->offsetExists($connection);
    }

    private static function waitForSqlite(Connection $connection, string ...$statements): void
    {
        $previousWait = self::shortenWait($connection);

        try {
            foreach ($statements as $statement) {
                $connection->getPdo()->exec($statement);
            }
        } catch (PDOException $pdoException) {
            throw self::shouldTryAgain($pdoException, nested: false) ? new PageTreeBusyException($pdoException) : $pdoException;
        } finally {
            self::restoreWait($connection, $previousWait);
        }
    }

    /** @return WeakMap<Connection, true> */
    private static function held(): WeakMap
    {
        return self::$held ??= new WeakMap;
    }

    /**
     * After a deadlock, or when a newer MariaDB finds a row changed since it was read, the database has undone
     * the caller's transaction too, and Laravel can only run that again if it still sees that error, so inside
     * a transaction only a wait that ran out is reworded.
     */
    private static function shouldTryAgain(Throwable $exception, bool $nested): bool
    {
        $waited = Str::contains($exception->getMessage(), ['Lock wait timeout exceeded', 'canceling statement due to lock timeout', 'database is locked', 'database table is locked']);

        return $waited || (! $nested && Str::contains($exception->getMessage(), ['Deadlock found', 'deadlock detected', 'Record has changed since last read']));
    }

    /** The wait the session had before, or null when it was already short enough. */
    private static function shortenWait(Connection $connection): ?int
    {
        $family = self::family($connection);
        $previous = $connection->scalar(match ($family) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => LockWaitStatements::MYSQL_READ,
            DatabaseFamily::PostgreSql => LockWaitStatements::POSTGRES_READ,
            DatabaseFamily::Sqlite => LockWaitStatements::SQLITE_READ,
        }, useReadPdo: false);

        if (! is_numeric($previous)) {
            return null;
        }

        $limit = in_array($family, [DatabaseFamily::MySql, DatabaseFamily::MariaDb], true) ? self::WAIT_SECONDS : self::WAIT_SECONDS * 1000;

        // PostgreSQL waits for ever at 0; SQLite does not wait at all.
        if ((int) $previous <= $limit && ((int) $previous !== 0 || $family !== DatabaseFamily::PostgreSql)) {
            return null;
        }

        self::setWait($connection, $limit);

        return (int) $previous;
    }

    private static function restoreWait(Connection $connection, ?int $previous): void
    {
        if ($previous === null) {
            return;
        }

        try {
            self::setWait($connection, $previous);
        } catch (Throwable) {
            // PostgreSQL refuses every statement until a failed transaction is rolled back, and that
            // rollback puts the setting back; a lost connection takes its settings with it.
        }
    }

    private static function setWait(Connection $connection, int $wait): void
    {
        $connection->statement(sprintf(match (self::family($connection)) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => LockWaitStatements::MYSQL_SET,
            DatabaseFamily::PostgreSql => LockWaitStatements::POSTGRES_SET,
            DatabaseFamily::Sqlite => LockWaitStatements::SQLITE_SET,
        }, $wait));
    }

    /** A host can have a connection of its own to a database that Capell does not know; there is nothing to wait for there. */
    private static function isSqlite(Connection $connection): bool
    {
        try {
            return self::family($connection) === DatabaseFamily::Sqlite;
        } catch (UnsupportedDatabaseDriver) {
            return false;
        }
    }

    private static function family(Connection $connection): DatabaseFamily
    {
        return resolve(DatabasePlatformRegistry::class)->for($connection)->family();
    }
}
