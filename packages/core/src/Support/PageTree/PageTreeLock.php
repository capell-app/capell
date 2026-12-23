<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageTree;

use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Support\TableName;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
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

    /** Whether the change in progress on this connection is the one whose turn it is. */
    public static function isHeld(Connection $connection): bool
    {
        return self::held()->offsetExists($connection);
    }

    /** @return WeakMap<Connection, true> */
    private static function held(): WeakMap
    {
        return self::$held ??= new WeakMap;
    }

    /**
     * After a deadlock the database has undone the caller's transaction too, and Laravel can only run that
     * again if it still sees a deadlock, so inside a transaction only a wait that ran out is reworded.
     */
    private static function shouldTryAgain(Throwable $exception, bool $nested): bool
    {
        $waited = Str::contains($exception->getMessage(), ['Lock wait timeout exceeded', 'canceling statement due to lock timeout', 'database is locked', 'database table is locked']);

        return $waited || (! $nested && Str::contains($exception->getMessage(), ['Deadlock found', 'deadlock detected']));
    }

    /** The wait the session had before, or null when it was already short enough. */
    private static function shortenWait(Connection $connection): ?string
    {
        $previous = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->scalar('select @@session.innodb_lock_wait_timeout', useReadPdo: false),
            'pgsql' => $connection->scalar("select setting from pg_settings where name = 'lock_timeout'", useReadPdo: false),
            'sqlite' => $connection->scalar('pragma busy_timeout', useReadPdo: false),
            default => null,
        };

        if (! is_numeric($previous)) {
            return null;
        }

        $limit = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? self::WAIT_SECONDS : self::WAIT_SECONDS * 1000;

        // PostgreSQL waits for ever at 0; SQLite does not wait at all.
        if ((int) $previous <= $limit && ((int) $previous !== 0 || $connection->getDriverName() !== 'pgsql')) {
            return null;
        }

        self::setWait($connection, (string) $limit);

        return (string) $previous;
    }

    private static function restoreWait(Connection $connection, ?string $previous): void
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

    private static function setWait(Connection $connection, string $wait): void
    {
        $wait = (int) $wait;

        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->statement('set session innodb_lock_wait_timeout = ' . $wait),
            'pgsql' => $connection->statement('set lock_timeout = ' . $wait),
            'sqlite' => $connection->statement('pragma busy_timeout = ' . $wait),
            default => null,
        };
    }
}
