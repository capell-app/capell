<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

use Capell\Core\Actions\PublicRead\WithdrawPublicReadProjectionsAction;
use Capell\Core\Events\StoredCopiesOutdated;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;
use Throwable;

/**
 * Remembers that a committed save still has caches to clear.
 *
 * The save itself writes a row, which is removed once its caches are cleared. While a committed row is
 * there, stored copies may be older than the content, so visitors get pages made from the database. A row
 * that stays belongs to a process that stopped: the next visitor, or the check that runs every minute,
 * clears everything once and removes it.
 *
 * The rows live in the table of owed withdrawals, which that same check already reads.
 */
final class UnfinishedClearings implements Resettable
{
    public const string STEP = 'core.after-save';

    /** Longer than any clearing takes. */
    private const int LOST_AFTER_SECONDS = 60;

    /** @var list<string> */
    private array $done = [];

    /**
     * Rows of a save that is still open in this process: its content is not public yet.
     *
     * @var array<string, true>
     */
    private array $open = [];

    /** While the row is being written. The end of that step is not the end of a save. */
    private bool $writing = false;

    /** Write the row in the save's own transaction. Null when there is nowhere to write it yet. */
    public function expect(string $connection): ?string
    {
        if ($connection !== DB::getDefaultConnection() || ! $this->hasTable()) {
            return null;
        }

        $receipt = 'save:' . Str::ulid();
        $this->writing = true;

        try {
            // A step of its own: PostgreSQL refuses the rest of a save after an error, even one that is caught.
            DB::transaction(fn (): bool => DB::table($this->table())->insert([
                'revision' => $receipt,
                'step' => self::STEP,
                'scope' => 'all',
                'site_id' => null,
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (Throwable $throwable) {
            ConcurrencyErrors::rethrow($throwable);
            report($throwable);

            return null;
        } finally {
            $this->writing = false;
        }

        $this->open[$receipt] = true;

        return $receipt;
    }

    #[Override]
    public function flushOctaneState(): void
    {
        $this->open = [];
        $this->writing = false;
    }

    /**
     * These saves are committed or undone.
     *
     * @param  list<string>  $receipts
     */
    public function closed(array $receipts): void
    {
        $this->open = array_diff_key($this->open, array_flip($receipts));
    }

    /**
     * The caches of these saves are cleared. Their rows go when everything else that waited for the commit
     * is done too, as packages clear caches of their own then.
     *
     * @param  list<string>  $receipts
     */
    public function done(array $receipts): void
    {
        $this->done = [...$this->done, ...$receipts];
    }

    public function removeDone(): void
    {
        // The step that writes a row ends inside the save it belongs to, and that save can still be undone.
        if ($this->done === [] || $this->writing) {
            return;
        }

        $receipts = $this->done;
        $this->done = [];

        try {
            DB::table($this->table())->where('step', self::STEP)->whereIn('revision', $receipts)->delete();
        } catch (Throwable $throwable) {
            // The row stays and everything is cleared once more, which is safe.
            report($throwable);
        }
    }

    /** Whether stored copies may be out of date now. Clears for a process that stopped before it could. */
    public function areWaiting(): bool
    {
        if (! $this->hasTable()) {
            return false;
        }

        try {
            $since = DB::table($this->table())
                ->where('step', self::STEP)
                ->when($this->open !== [], fn (Builder $rows): Builder => $rows->whereNotIn('revision', array_keys($this->open)))
                ->min('created_at');

            if ($since === null) {
                return false;
            }

            if (! Date::parse($since)->lte(now()->subSeconds(self::LOST_AFTER_SECONDS))) {
                return true;
            }

            return ! $this->finishLost();
        } catch (Throwable $throwable) {
            report($throwable);

            return true;
        }
    }

    /** Clear every stored copy for the saves whose own clearing never finished. Returns whether none is left. */
    public function finishLost(): bool
    {
        if (! $this->hasTable()) {
            return true;
        }

        $rows = DB::table($this->table())->where('step', self::STEP);
        $lost = (clone $rows)->where('created_at', '<=', now()->subSeconds(self::LOST_AFTER_SECONDS))->pluck('id')->all();

        if ($lost !== []) {
            // First the copies, then the rows: stopping in between only clears once more.
            resolve(CapellCacheManager::class)->flushCache();
            event(new StoredCopiesOutdated);
            (clone $rows)->whereIn('id', $lost)->delete();
        }

        return $rows->doesntExist();
    }

    private function hasTable(): bool
    {
        return resolve(RuntimeSchemaState::class)->hasTable($this->table());
    }

    private function table(): string
    {
        return TableName::resolve(WithdrawPublicReadProjectionsAction::TABLE);
    }
}
