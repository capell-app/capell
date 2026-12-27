<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Octane\Resettable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Override;
use WeakMap;

/**
 * Keeps the answer to a question about somebody's access for the rest of one routed request, and forgets
 * it as soon as something is written that can change it.
 *
 * Every statement Laravel runs is looked at, a query as much as a model. An answer outlives a statement only
 * when that is a read, or a single insert or update which names none of the tables the answer depends on.
 * Anything else forgets it: a delete (it can reach other tables through their foreign keys), a change of a
 * table's structure, a procedure, several statements in one.
 *
 * The answers live on the request itself, so they end with it. The next Octane turn and the next queued job
 * use none given before them, also when they share a request object. A command keeps nothing.
 */
final class AccessReadMemo implements Resettable
{
    private const string ATTRIBUTE = 'capell.access_read_memo';

    /** Counts what can change an answer, in any request of this process: an answer given before the last one is not used. */
    private int $changes = 0;

    /** @var array<string, true> Tables an answer depends on, beside those of roles and permissions. */
    private array $watchedTables = [];

    /** @var WeakMap<Connection, true> Connections whose writes were seen here. */
    private WeakMap $writers;

    /** @var WeakMap<Connection, int> The level of the outermost transaction a routed request opened. */
    private WeakMap $opened;

    /** @var WeakMap<Connection, true> Connections with a change of access in such a transaction. */
    private WeakMap $undecided;

    public function __construct()
    {
        $this->writers = new WeakMap;
        $this->opened = new WeakMap;
        $this->undecided = new WeakMap;
    }

    public static function watch(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, static fn (QueryExecuted $event) => resolve(self::class)->executed($event));
        $events->listen(TransactionBeginning::class, static fn (TransactionBeginning $event) => resolve(self::class)->began($event->connection));
        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], static fn (TransactionCommitted|TransactionRolledBack $event) => resolve(self::class)->ended($event));
    }

    #[Override]
    public function flushOctaneState(): void
    {
        $this->changes++;
    }

    /**
     * @param  list<string>  $tables  Tables the answer depends on, beside those of roles and permissions.
     * @param  Closure(): bool  $resolve
     */
    public function remember(string $key, array $tables, Closure $resolve): bool
    {
        $request = $this->routedRequest();

        if (! $request instanceof Request || $this->mayHaveMissedAWrite() || $this->hasOpenChange()) {
            return $resolve();
        }

        /** @var array<string, array{answer: bool, changes: int}> $kept */
        $kept = $request->attributes->get(self::ATTRIBUTE, []);

        if (($kept[$key]['changes'] ?? null) === $this->changes) {
            return $kept[$key]['answer'];
        }

        foreach ($tables as $table) {
            $this->watchedTables[$table] = true;
        }

        $changes = $this->changes;
        $kept[$key] = ['answer' => $resolve(), 'changes' => $changes];
        $request->attributes->set(self::ATTRIBUTE, $kept);

        return $kept[$key]['answer'];
    }

    private function executed(QueryExecuted $event): void
    {
        if ($event->connection->hasModifiedRecords()) {
            $this->writers[$event->connection] = true;
        }

        if (! $this->canChangeAnAnswer($event->sql)) {
            return;
        }

        $this->changes++;

        if ($event->connection->transactionLevel() > 0) {
            $this->undecided[$event->connection] = true;
        }
    }

    private function began(Connection $connection): void
    {
        // One opened before the request ends after it, so it cannot be undone while an answer is kept.
        if ($this->routedRequest() instanceof Request) {
            $this->opened[$connection] = min($this->opened[$connection] ?? PHP_INT_MAX, $connection->transactionLevel());
        }
    }

    private function ended(TransactionCommitted|TransactionRolledBack $event): void
    {
        // Undone, or only now to be seen from another connection.
        if ($event instanceof TransactionRolledBack || isset($this->undecided[$event->connection])) {
            $this->changes++;
        }
    }

    private function canChangeAnAnswer(string $sql): bool
    {
        // Asked first, because a read can have anything behind it.
        if (str_contains($sql, ';')) {
            return true;
        }

        if (preg_match('/^[\s(]*(?:select|pragma)\b/i', $sql) === 1) {
            return false;
        }

        if (preg_match('/^\s*(?:insert(?:\s+or\s+\w+|\s+ignore)?\s+into|update(?:\s+or\s+\w+)?)\s/i', $sql) !== 1) {
            return true;
        }

        $roleTables = config('permission.table_names', []);

        // Also true for a longer name that holds one of these, which costs one question more and nothing else.
        return array_any(
            [...array_values(is_array($roleTables) ? $roleTables : []), ...array_keys($this->watchedTables)],
            static fn (mixed $table): bool => is_string($table) && $table !== '' && stripos($sql, $table) !== false,
        );
    }

    /** A connection that wrote without telling anybody: what it wrote is not known. */
    private function mayHaveMissedAWrite(): bool
    {
        $missed = false;

        foreach (DB::getConnections() as $connection) {
            if (! $connection->hasModifiedRecords()) {
                unset($this->writers[$connection]);
            } elseif (! isset($this->writers[$connection])) {
                $missed = true;
            }
        }

        return $missed;
    }

    /**
     * Until a change of access is committed it can still be undone, sometimes without word of it (a lost
     * connection, a deadlock), and another connection does not see it yet. No answer given meanwhile is kept.
     */
    private function hasOpenChange(): bool
    {
        $isOpen = false;

        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() >= ($this->opened[$connection] ?? PHP_INT_MAX)) {
                $isOpen = $isOpen || isset($this->undecided[$connection]);

                continue;
            }

            if (isset($this->opened[$connection], $this->undecided[$connection])) {
                $this->changes++;
            }

            unset($this->opened[$connection], $this->undecided[$connection]);
        }

        return $isOpen;
    }

    private function routedRequest(): ?Request
    {
        $request = app()->bound('request') ? resolve('request') : null;

        return $request instanceof Request && $request->route() !== null ? $request : null;
    }
}
