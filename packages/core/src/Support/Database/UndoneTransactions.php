<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitting;
use PDO;
use PDOException;
use PDOStatement;
use WeakMap;

/**
 * MySQL and MariaDB undo the whole transaction when they stop one of two saves that are in each other's way.
 * Code in between that catches the error and carries on, in this package or any other, would write the rest
 * outside every transaction, and the save would be half there.
 *
 * So when a statement fails inside a transaction and the code carries on, the database is asked before the
 * next statement, and before the commit, whether the transaction is still there. If it is not, everything
 * after it fails too until the save has ended. A save in which nothing fails is not asked about.
 *
 * MySQL and MariaDB also end the transaction, and keep what it wrote, when a table changes in it. A statement that
 * fails after that undid nothing, so its own error is the one to see.
 */
final class UndoneTransactions
{
    /** @var WeakMap<Connection, string|null> The last statement a connection started, until it has succeeded. */
    private WeakMap $unanswered;

    /** @var WeakMap<Connection, bool> Connections whose open transaction the database has undone. */
    private WeakMap $undone;

    public function __construct()
    {
        $this->unanswered = new WeakMap;
        $this->undone = new WeakMap;
    }

    /** @param  iterable<mixed, Connection>  $connections  Connections made before this package was started. */
    public static function watch(Dispatcher $events, iterable $connections = []): void
    {
        $transactions = new self;

        foreach ($connections as $connection) {
            $transactions->follow($connection);
        }

        $events->listen(ConnectionEstablished::class, $transactions->connected(...));
        $events->listen(QueryExecuted::class, $transactions->answered(...));
        $events->listen(TransactionBeginning::class, $transactions->began(...));
        $events->listen(TransactionCommitting::class, $transactions->committing(...));
    }

    private function connected(ConnectionEstablished $event): void
    {
        $this->follow($event->connection);
    }

    private function follow(Connection $connection): void
    {
        // The event comes again when a connection is renewed, and a callback cannot be taken away.
        if (isset($this->undone[$connection])) {
            return;
        }

        $this->undone[$connection] = false;
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
            $this->stopWhenUndone($connection);
            // The driver knows this from the last answer, so it costs no question.
            $this->unanswered[$connection] = $connection->transactionLevel() > 0 && $connection->getPdo()->inTransaction() ? $query : null;
        });
    }

    private function answered(QueryExecuted $event): void
    {
        // Another listener can have run a statement of its own by now, and that one can have failed.
        if (($this->unanswered[$event->connection] ?? null) === $event->sql) {
            $this->unanswered[$event->connection] = null;
        }
    }

    private function began(TransactionBeginning $event): void
    {
        if ($event->connection->transactionLevel() === 1) {
            $this->unanswered[$event->connection] = null;
            $this->undone[$event->connection] = false;
        }
    }

    private function committing(TransactionCommitting $event): void
    {
        $this->stopWhenUndone($event->connection);
    }

    private function stopWhenUndone(Connection $connection): void
    {
        if ($connection->transactionLevel() === 0) {
            return;
        }

        if (! ($this->undone[$connection] ?? false)) {
            if (($this->unanswered[$connection] ?? null) === null) {
                return;
            }

            $this->undone[$connection] = $this->isGone($connection->getPdo());
            $this->unanswered[$connection] = null;
        }

        throw_if($this->undone[$connection], DeadlockException::class, 'Deadlock found when trying to get lock: the database undid this save earlier, and the error was caught on the way.');
    }

    private function isGone(PDO $database): bool
    {
        try {
            // The driver learns that the transaction has gone from the answer to the next statement.
            $answer = $database->query('select 1');
            $answer instanceof PDOStatement && $answer->fetchAll();
        } catch (PDOException) {
            // PostgreSQL refuses every later statement of a stopped transaction itself, and says so better.
            return false;
        }

        return ! $database->inTransaction();
    }
}
