<?php

declare(strict_types=1);

use Capell\Core\Support\Database\ConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\AggregateRoots\Exceptions\CouldNotPersistAggregate;

function queryStoppedBy(string $message): QueryException
{
    return new QueryException('mysql', 'update', [], new PDOException($message));
}

it("knows an error that came from two changes in each other's way, wrapped or not", function (): void {
    $deadlock = queryStoppedBy('Deadlock found when trying to get lock; try restarting transaction');

    expect(ConcurrencyErrors::caused($deadlock))->toBeTrue()
        ->and(ConcurrencyErrors::caused(new RuntimeException('Clearing failed', previous: $deadlock)))->toBeTrue()
        ->and(ConcurrencyErrors::caused(new CouldNotPersistAggregate('The page has a newer version.')))->toBeTrue()
        ->and(ConcurrencyErrors::caused(queryStoppedBy('Unknown column')))->toBeFalse()
        ->and(ConcurrencyErrors::waitedTooLong($deadlock))->toBeFalse()
        ->and(ConcurrencyErrors::waitedTooLong(queryStoppedBy('Lock wait timeout exceeded; try restarting transaction')))->toBeTrue();
});

it('stops a save, but not a request that saves nothing', function (): void {
    $deadlock = queryStoppedBy('Deadlock found when trying to get lock; try restarting transaction');

    expect(static fn () => ConcurrencyErrors::rethrow($deadlock))->toThrow(QueryException::class);
    ConcurrencyErrors::rethrow(new RuntimeException('Not this one'));

    DB::rollBack();

    try {
        ConcurrencyErrors::rethrow($deadlock);
        expect(ConcurrencyErrors::inTransaction())->toBeFalse();
    } finally {
        DB::beginTransaction();
    }
});
