<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database;

use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;
use Throwable;

/**
 * When two saves need the same rows, the database can stop one of them and undo its whole transaction.
 * Code that catches the error and carries on would then write the rest of the save outside any transaction,
 * so every catch that a save can pass through hands the error to one of these first.
 */
final class ConcurrencyErrors
{
    private static int $triedAgain = 0;

    /**
     * Throw it again when it stopped a transaction that is still open here, so the whole save stops, or when
     * the work it stopped is tried again.
     */
    public static function rethrow(Throwable $throwable): void
    {
        throw_if((self::$triedAgain > 0 || self::inTransaction()) && self::caused($throwable), $throwable);
    }

    /**
     * Do work that its caller does again when it is stopped, so that nothing in it skips a part and carries on.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function whileTriedAgain(Closure $work): mixed
    {
        self::$triedAgain++;

        try {
            return $work();
        } finally {
            self::$triedAgain--;
        }
    }

    /** Whether the error, or one it was wrapped in, came from two changes in each other's way. */
    public static function caused(Throwable $throwable): bool
    {
        $detector = app()->bound(ConcurrencyErrorDetectorContract::class)
            ? resolve(ConcurrencyErrorDetectorContract::class)
            : new ConcurrencyErrorDetector;

        for ($error = $throwable; $error instanceof Throwable; $error = $error->getPrevious()) {
            if ($error instanceof DeadlockException || $error instanceof CouldNotPersistAggregate || $detector->causedByConcurrencyError($error)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the database gave up waiting for rows, instead of undoing one of two changes at once. */
    public static function waitedTooLong(Throwable $throwable): bool
    {
        for ($error = $throwable; $error instanceof Throwable; $error = $error->getPrevious()) {
            if (Str::contains($error->getMessage(), ['Lock wait timeout exceeded', 'lock timeout', 'database is locked'], ignoreCase: true)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the error is SQLite's, which is the same after a long wait and when it refuses at once. */
    public static function mayHaveRefusedAtOnce(Throwable $throwable): bool
    {
        for ($error = $throwable; $error instanceof Throwable; $error = $error->getPrevious()) {
            if (Str::contains($error->getMessage(), 'database is locked', ignoreCase: true)) {
                return true;
            }
        }

        return false;
    }

    public static function inTransaction(): bool
    {
        return array_any(DB::getConnections(), static fn (mixed $connection): bool => $connection->transactionLevel() > 0);
    }
}
