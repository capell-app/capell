<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Core\Support\PageTree\PageTreeLock;
use Closure;
use Illuminate\Database\Events\TransactionBeginning;
use Throwable;

/**
 * On SQLite, a button that changes something waits for whatever else is writing, such as the scheduler, before it reads
 * anything. Nothing has been done by then, so nothing is done twice. The other databases wait by themselves.
 */
final class WaitBeforeChanging
{
    private static int $requests = 0;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $request
     * @return TResult
     */
    public static function during(Closure $request): mixed
    {
        self::$requests++;

        try {
            return $request();
        } finally {
            self::$requests--;
        }
    }

    public static function transactionBegan(TransactionBeginning $event): void
    {
        $connection = $event->connection;

        if (self::$requests === 0 || $connection->getDriverName() !== 'sqlite' || $connection->transactionLevel() !== 1 || ! SayWhyItFailed::isOurs()) {
            return;
        }

        try {
            PageTreeLock::waitToBegin($connection);
        } catch (Throwable $throwable) {
            // Whoever began it never gets to know that it began, so nobody else would end it.
            $connection->rollBack();

            throw $throwable;
        }
    }
}
