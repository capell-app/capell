<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Override;
use Throwable;

/**
 * Keeps the cache work of a save until the save is committed, and then does each piece of it once, however
 * many records the save touched.
 *
 * Inside the transaction a cleared key could be filled again with the old content before the commit, a save
 * that is undone would have cleared pages for nothing, and with the database cache every cleared key would
 * stay locked until the save ends, so people saving at the same moment would wait for each other.
 *
 * The work runs before the request that saved is answered. A process that stops in between leaves a row
 * behind; see UnfinishedClearings.
 */
final class AfterSave implements Resettable
{
    private const int ATTEMPTS = 3;

    /** Laravel binds its manager under this name only. Asked for by class, the container makes a new, empty one. */
    private const string TRANSACTIONS = 'db.transactions';

    /**
     * Work per open transaction, dropped with it when it is rolled back.
     *
     * @var array<int, array{transaction: DatabaseTransactionRecord, receipt: string|null, work: array<int, array<string, array{items: array<string, mixed>, run: Closure(array<string, mixed>): void}>>}>
     */
    private array $held = [];

    /** @var array<int, array<string, array{items: array<string, mixed>, run: Closure(array<string, mixed>): void}>> */
    private array $queue = [];

    private bool $running = false;

    public function __construct(
        private readonly Application $app,
        private readonly UnfinishedClearings $unfinished,
    ) {}

    /**
     * Do this once after the save, or now when nothing is being saved.
     *
     * @param  Closure(): mixed  $work
     */
    public function once(string $key, Closure $work, AfterSaveStep $step = AfterSaveStep::Clear): void
    {
        $this->collect($key, [], static function () use ($work): void {
            $work();
        }, $step);
    }

    /**
     * Gather items from every record a save touches, and handle them together once after the save. An item
     * given twice counts once, as last given.
     *
     * @param  array<string, mixed>  $items
     * @param  Closure(array<string, mixed>): void  $run
     */
    public function collect(string $key, array $items, Closure $run, AfterSaveStep $step = AfterSaveStep::Clear): void
    {
        $transaction = $this->running ? null : $this->openTransaction();

        if ($transaction instanceof DatabaseTransactionRecord) {
            $id = $this->hold($transaction);
            $work = $this->held[$id]['work'][$step->value] ?? [];
            $this->add($work, $key, $items, $run);
            $this->held[$id]['work'][$step->value] = $work;

            return;
        }

        $this->queue[$step->value] ??= [];
        $this->add($this->queue[$step->value], $key, $items, $run);

        if (! $this->running && ($failure = $this->run()) instanceof Throwable) {
            throw $failure;
        }
    }

    /** Whether work given now waits: a save is open, or its work is being done. */
    public function isWaiting(): bool
    {
        return $this->running || $this->openTransaction() instanceof DatabaseTransactionRecord;
    }

    #[Override]
    public function flushOctaneState(): void
    {
        $this->held = [];
        $this->queue = [];
        $this->running = false;
    }

    /**
     * Start holding work for this transaction. The first callback of a commit runs the work of every
     * transaction inside it, so it is done once.
     */
    private function hold(DatabaseTransactionRecord $transaction): int
    {
        $id = spl_object_id($transaction);

        if (isset($this->held[$id])) {
            return $id;
        }

        // The row must be written by the save itself, so that both exist or neither does.
        $receipt = $this->hasReceipt($transaction) ? null : $this->unfinished->expect($transaction->connection);
        $this->held[$id] = ['transaction' => $transaction, 'receipt' => $receipt, 'work' => []];

        $transaction->addCallback(fn () => $this->release($transaction->connection));
        $transaction->addCallbackForRollback(function () use ($id, $receipt): void {
            unset($this->held[$id]);
            $this->unfinished->closed($receipt === null ? [] : [$receipt]);

            // Undone: what was read of it must not be used either.
            $this->held === []
                ? $this->app->make(CapellCacheManager::class)->forgetSave()
                : $this->app->make(CapellCacheManager::class)->flushLocalCache();
        });

        return $id;
    }

    private function hasReceipt(DatabaseTransactionRecord $transaction): bool
    {
        for ($parent = $transaction->parent; $parent instanceof DatabaseTransactionRecord; $parent = $parent->parent) {
            if (isset($this->held[spl_object_id($parent)])) {
                return true;
            }
        }

        return false;
    }

    private function release(string $connection): void
    {
        $receipts = [];

        foreach ($this->held as $id => $held) {
            if ($held['transaction']->connection !== $connection) {
                continue;
            }

            unset($this->held[$id]);
            $receipts[] = $held['receipt'];

            foreach ($held['work'] as $step => $work) {
                $this->queue[$step] ??= [];

                foreach ($work as $key => $entry) {
                    $this->add($this->queue[$step], $key, $entry['items'], $entry['run']);
                }
            }
        }

        if ($receipts === []) {
            return;
        }

        $receipts = array_values(array_filter($receipts, is_string(...)));
        $this->unfinished->closed($receipts);
        $this->app->make(CapellCacheManager::class)->flushLocalCache();
        $failure = $this->run();
        $this->app->make(CapellCacheManager::class)->forgetSave();

        if ($failure instanceof Throwable) {
            // The save is committed: the person has saved. The row stays, so everything is cleared later.
            report($failure);

            return;
        }

        $this->unfinished->done($receipts);
    }

    /** Does the queued work in order, all of it even when a part fails, and returns the first failure. */
    private function run(): ?Throwable
    {
        $failure = null;
        $this->running = true;

        try {
            while (($entry = $this->next()) !== null) {
                try {
                    $this->attempt($entry['run'], $entry['items']);
                } catch (Throwable $throwable) {
                    $failure ??= $throwable;
                }
            }
        } finally {
            $this->running = false;
        }

        return $failure;
    }

    /**
     * Two people's clearings can be in each other's way too. Clearing twice is harmless.
     *
     * @param  Closure(array<string, mixed>): void  $run
     * @param  array<string, mixed>  $items
     */
    private function attempt(Closure $run, array $items): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                ConcurrencyErrors::whileTriedAgain(static function () use ($run, $items): void {
                    $run($items);
                });

                return;
            } catch (Throwable $throwable) {
                throw_if($attempt === self::ATTEMPTS || ConcurrencyErrors::inTransaction() || ! ConcurrencyErrors::caused($throwable), $throwable);
            }
        }
    }

    /** @return array{items: array<string, mixed>, run: Closure(array<string, mixed>): void}|null */
    private function next(): ?array
    {
        foreach (AfterSaveStep::cases() as $step) {
            $key = array_key_first($this->queue[$step->value] ?? []);

            if ($key !== null) {
                $entry = $this->queue[$step->value][$key];
                unset($this->queue[$step->value][$key]);

                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{items: array<string, mixed>, run: Closure(array<string, mixed>): void}>  $work
     * @param  array<string, mixed>  $items
     * @param  Closure(array<string, mixed>): void  $run
     */
    private function add(array &$work, string $key, array $items, Closure $run): void
    {
        $work[$key] ??= ['items' => [], 'run' => $run];
        $work[$key]['run'] = $run;

        foreach ($items as $name => $item) {
            $work[$key]['items'][$name] = $item;
        }
    }

    /** The innermost transaction that after-commit work belongs to; none when only a test's own is open. */
    private function openTransaction(): ?DatabaseTransactionRecord
    {
        $transactions = $this->app->make(self::TRANSACTIONS);

        return $transactions instanceof DatabaseTransactionsManager ? $transactions->callbackApplicableTransactions()->last() : null;
    }
}
