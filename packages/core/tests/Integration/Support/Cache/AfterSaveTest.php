<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\WithdrawPublicReadProjectionsAction;
use Capell\Core\Events\StoredCopiesOutdated;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\AfterSaveStep;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Repository;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);
    $this->afterSave = resolve(AfterSave::class);
    $this->done = [];
    $this->note = fn (string $what): Closure => function () use ($what): void {
        $this->done[] = $what;
    };
});

function unfinishedClearings(): int
{
    return DB::table(WithdrawPublicReadProjectionsAction::TABLE)->where('step', UnfinishedClearings::STEP)->count();
}

function deadlock(): QueryException
{
    return new QueryException('mysql', 'update', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
}

it('does each piece of work once after the save, in the order of the steps', function (): void {
    DB::transaction(function (): void {
        $this->afterSave->once('last', ($this->note)('last'), AfterSaveStep::Finish);
        $this->afterSave->once('clear', ($this->note)('clear'));
        $this->afterSave->once('clear', ($this->note)('clear'));
        $this->afterSave->once('mark', ($this->note)('mark'), AfterSaveStep::Mark);

        expect($this->done)->toBe([])->and($this->afterSave->isWaiting())->toBeTrue();
    });

    expect($this->done)->toBe(['mark', 'clear', 'last'])->and($this->afterSave->isWaiting())->toBeFalse();
});

it('handles the records of one save together', function (): void {
    $collect = fn (string $record) => $this->afterSave->collect('records', [$record => $record], function (array $records): void {
        $this->done[] = array_values($records);
    });

    DB::transaction(function () use ($collect): void {
        $collect('page');
        DB::transaction(static fn () => $collect('address'));
        $collect('page');
    });

    expect($this->done)->toHaveCount(1)->and(array_merge(...$this->done))->toEqualCanonicalizing(['page', 'address']);
});

it('does the work at once when nothing is being saved', function (): void {
    $this->afterSave->once('clear', ($this->note)('clear'));

    expect($this->done)->toBe(['clear'])->and(unfinishedClearings())->toBe(0);
});

it('clears nothing for a save that is undone, and leaves no row', function (): void {
    $cache = resolve(CapellCacheManager::class);
    $cache->setToCache('kept', 'Old');

    DB::beginTransaction();
    $cache->removeCacheKey('kept');
    $this->afterSave->once('clear', ($this->note)('clear'));
    expect($cache->getFromCache('kept'))->toBeNull()->and(unfinishedClearings())->toBe(1);
    DB::rollBack();

    expect($this->done)->toBe([])
        ->and($cache->getFromCache('kept'))->toBe('Old')
        ->and(unfinishedClearings())->toBe(0);
});

it('drops only the part of a save that is undone', function (): void {
    DB::transaction(function (): void {
        $this->afterSave->once('kept', ($this->note)('kept'));
        DB::beginTransaction();
        $this->afterSave->once('undone', ($this->note)('undone'));
        DB::rollBack();
    });

    expect($this->done)->toBe(['kept'])->and(unfinishedClearings())->toBe(0);
});

it('does not fill a cache with content that is not committed', function (): void {
    $cache = resolve(CapellCacheManager::class);

    DB::beginTransaction();
    $cache->removeCacheKey('title');
    $cache->rememberCache('title', static fn (): string => 'Not committed');
    DB::rollBack();

    expect($cache->getFromCache('title'))->toBeNull();
});

it('keeps the row until everything that waited for the commit is done', function (): void {
    $during = null;

    DB::transaction(function () use (&$during): void {
        $this->afterSave->once('clear', ($this->note)('clear'));
        DB::afterCommit(static function () use (&$during): void {
            $during = [unfinishedClearings(), resolve(UnfinishedClearings::class)->areWaiting()];
        });
    });

    expect($during)->toBe([1, true])
        ->and(unfinishedClearings())->toBe(0)
        ->and(resolve(UnfinishedClearings::class)->areWaiting())->toBeFalse();
});

it('removes the row of a finished save when a later save in the same commit is undone', function (): void {
    DB::transaction(function (): void {
        $this->afterSave->once('clear', ($this->note)('clear'));
        DB::afterCommit(function (): void {
            try {
                DB::transaction(function (): void {
                    $this->afterSave->once('second', ($this->note)('second'));

                    throw new RuntimeException('Undone');
                });
            } catch (RuntimeException) {
                // Only the second save is undone.
            }
        });
    });

    expect($this->done)->toBe(['clear'])
        ->and(unfinishedClearings())->toBe(0)
        ->and(resolve(UnfinishedClearings::class)->areWaiting())->toBeFalse();
});

it('tries the clearing again when another one was in its way', function (): void {
    $name = 'db.transactions';
    expect(unfinishedClearings())->toBe(0);

    // As in a request, where no transaction of a test is open around the save.
    DB::commit();
    $ofTheTest = resolve($name);
    app()->instance($name, $manager = new DatabaseTransactionsManager);
    DB::connection()->setTransactionManager($manager);

    try {
        DB::transaction(function (): void {
            $this->afterSave->once('clear', function (): void {
                $this->done[] = 'clear';
                throw_if(count($this->done) < 3, deadlock());
            });
        });
    } finally {
        app()->instance($name, $ofTheTest);
        DB::connection()->setTransactionManager($ofTheTest);
        DB::beginTransaction();
    }

    expect($this->done)->toHaveCount(3)->and(unfinishedClearings())->toBe(0);
});

it('does not skip a clearing that another one was in the way of', function (): void {
    Cache::extend('contended', fn (): Repository => new Repository(new class extends ArrayStore
    {
        public function increment($key, $value = 1): never
        {
            throw deadlock();
        }
    }));
    config(['cache.default' => 'contended', 'cache.stores.contended.driver' => 'contended']);
    $clear = static fn () => new CapellCacheManager()->invalidateCachePattern('page-*');

    expect(static fn () => ConcurrencyErrors::whileTriedAgain($clear))->toThrow(QueryException::class);
});

it('clears everything later when the clearing after a save never finished', function (): void {
    Exceptions::fake();
    Event::fake([StoredCopiesOutdated::class]);
    $cache = resolve(CapellCacheManager::class);
    $cache->setToCache('title', 'Old');

    // A process that stops leaves the same behind as a clearing that fails: the row the save wrote.
    DB::transaction(function (): void {
        $this->afterSave->once('clear', static fn () => throw new RuntimeException('Stopped'));
        $this->afterSave->once('other', ($this->note)('the rest is still done'));
    });

    Exceptions::assertReported(RuntimeException::class);
    expect($this->done)->toBe(['the rest is still done'])
        ->and(unfinishedClearings())->toBe(1)
        ->and(resolve(UnfinishedClearings::class)->areWaiting())->toBeTrue()
        ->and($cache->getFromCache('title'))->toBe('Old');
    Event::assertNotDispatched(StoredCopiesOutdated::class);

    $this->travel(61)->seconds();

    expect(resolve(UnfinishedClearings::class)->areWaiting())->toBeFalse()
        ->and(unfinishedClearings())->toBe(0)
        ->and($cache->getFromCache('title'))->toBeNull();
    Event::assertDispatchedTimes(StoredCopiesOutdated::class, 1);
});

it('has the check that runs every minute clear for a process that stopped', function (): void {
    Exceptions::fake();
    DB::transaction(fn () => $this->afterSave->once('clear', static fn () => throw new RuntimeException('Stopped')));
    $this->travel(61)->seconds();

    expect(Artisan::call('capell:public-read:reconcile'))->toBe(0);

    expect(unfinishedClearings())->toBe(0);
});

it('writes each cleared key once however often a save clears it', function (): void {
    $forgotten = [];
    Event::listen(KeyForgotten::class, static function ($event) use (&$forgotten): void {
        $forgotten[] = $event->key;
    });
    $cache = resolve(CapellCacheManager::class);
    $cache->setToCache('title', 'Old');
    $cache->flushLocalCache();

    DB::transaction(static function () use ($cache): void {
        $cache->removeCacheKey('title');
        $cache->removeCacheKey('title');
        $cache->removeCacheKey('title');
    });

    expect($forgotten)->toHaveCount(1);
});
