<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * A connection of its own, because the tests' own transaction would hide what is really saved.
 */
beforeEach(function (): void {
    config()->set('database.connections.undone', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $this->saves = DB::connection('undone');
    Schema::connection('undone')->create('lines', static function ($table): void {
        $table->string('text');
    });
    Schema::connection('undone')->create('taken', static function ($table): void {
        $table->unsignedInteger('place')->primary();
    });
    $this->saves->table('taken')->insert(['place' => 1]);
});

afterEach(fn () => DB::purge('undone'));

/** What MySQL does with a deadlock: it undoes the transaction and refuses the statement. Here somebody catches it. */
function deadlockCaughtOnTheWay(): void
{
    try {
        DB::connection('undone')->insert('insert or rollback into taken values (1)');
    } catch (QueryException) {
        // Carries on.
    }
}

function lines(): int
{
    return DB::connection('undone')->table('lines')->count();
}

it('writes nothing more once the database has undone the save, however often the error is caught', function (): void {
    $attempts = 0;

    $save = function () use (&$attempts): void {
        $attempts++;
        $this->saves->table('lines')->insert(['text' => 'first']);
        deadlockCaughtOnTheWay();

        try {
            $this->saves->table('lines')->insert(['text' => 'second']);
        } catch (DeadlockException) {
            // This one carries on too.
        }

        $this->saves->table('lines')->insert(['text' => 'third']);
    };

    expect(fn () => $this->saves->transaction($save, 2))->toThrow(DeadlockException::class);

    expect(lines())->toBe(0)
        ->and($attempts)->toBe(2)
        ->and($this->saves->transactionLevel())->toBe(0);
});

it('does not call a save finished when its last statement was the one that was stopped', function (): void {
    $this->saves->beginTransaction();
    $this->saves->table('lines')->insert(['text' => 'first']);
    deadlockCaughtOnTheWay();

    expect(fn () => $this->saves->commit())->toThrow(DeadlockException::class);

    $this->saves->rollBack();
    expect(lines())->toBe(0);
});

it('stops a save in which a step inside it was undone', function (): void {
    expect(fn () => $this->saves->transaction(function (): void {
        $this->saves->table('lines')->insert(['text' => 'first']);

        try {
            $this->saves->transaction(static fn () => deadlockCaughtOnTheWay());
        } catch (Throwable) {
            // Carries on.
        }

        $this->saves->table('lines')->insert(['text' => 'second']);
    }))->toThrow(DeadlockException::class);

    expect(lines())->toBe(0);
});

it('lets a save go on after an error that undid nothing, and the next save start afresh', function (): void {
    $this->saves->transaction(function (): void {
        try {
            $this->saves->insert('insert into missing_table values (1)');
        } catch (QueryException) {
            // Only this statement failed.
        }

        $this->saves->table('lines')->insert(['text' => 'kept']);
    });

    try {
        $this->saves->transaction(static fn () => deadlockCaughtOnTheWay());
    } catch (DeadlockException) {
        // Undone.
    }

    $this->saves->transaction(fn () => $this->saves->table('lines')->insert(['text' => 'the next']));

    expect(lines())->toBe(2);
});

it('does not call a save undone when a change to a table had ended its transaction before anything failed', function (): void {
    $this->saves->beginTransaction();
    // MySQL and MariaDB save everything so far and end the transaction when a table changes.
    $this->saves->getPdo()->exec('COMMIT');
    $this->saves->table('lines')->insert(['text' => 'saved at once']);

    expect(fn () => $this->saves->insert('insert into missing_table values (1)'))->toThrow(QueryException::class)
        ->and(fn () => $this->saves->insert('insert into missing_table values (2)'))->toThrow(QueryException::class)
        ->and(lines())->toBe(1);

    $this->saves->getPdo()->exec('BEGIN');
    $this->saves->rollBack();
});

it('sees an error in a step that ran while an earlier statement was being reported', function (): void {
    $first = true;
    $listener = function (QueryExecuted $query) use (&$first): void {
        if ($first && $query->connectionName === 'undone') {
            $first = false;
            deadlockCaughtOnTheWay();
        }
    };
    // Ahead of every other listener.
    $listeners = Event::getRawListeners()[QueryExecuted::class] ?? [];
    Event::forget(QueryExecuted::class);
    Event::listen(QueryExecuted::class, $listener);
    array_walk($listeners, static fn (mixed $other) => Event::listen(QueryExecuted::class, $other));

    expect(fn () => $this->saves->transaction(function (): void {
        $this->saves->table('lines')->insert(['text' => 'first']);
        $this->saves->table('lines')->insert(['text' => 'second']);
    }))->toThrow(DeadlockException::class);

    expect(lines())->toBe(0);
});

it('asks the database nothing in a save in which nothing fails, also on a renewed connection', function (): void {
    $database = new class('sqlite::memory:') extends PDO
    {
        public int $asked = 0;

        #[Override]
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->asked++;

            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
    };
    $database->exec('create table lines (text varchar)');

    $this->saves->setPdo($database);
    event(new ConnectionEstablished($this->saves));

    $this->saves->transaction(function (): void {
        $this->saves->table('lines')->insert(['text' => 'first']);
        $this->saves->table('lines')->insert(['text' => 'second']);
    });

    expect($database->asked)->toBe(0)->and(lines())->toBe(2);
});
