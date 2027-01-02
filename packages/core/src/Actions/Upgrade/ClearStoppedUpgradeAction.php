<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\UpgradeLockHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Takes away what an upgrade that was stopped in the middle leaves behind: its lock, and its place in the history,
 * where it would otherwise stand as running for ever and keep the Upgrade page from starting another.
 */
final class ClearStoppedUpgradeAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  string|null  $freedByPerson  the id of a lock whose upgrade a person says is gone
     * @param  int|null  $ownRunId  the upgrade that asks, which can have started in the same second as the stopped one
     * @return UpgradeLockHolder|null whose lock was taken away
     */
    public function handle(?string $freedByPerson = null, ?int $ownRunId = null): ?UpgradeLockHolder
    {
        $lock = resolve(DatabaseUpgradeLock::class);
        $stopped = $freedByPerson === null
            ? $lock->clearStopped(CacheEnum::UpgradeLock->value)
            : $lock->free(CacheEnum::UpgradeLock->value, $freedByPerson);

        // An upgrade is written down before it takes the lock, so any that started later is another one. A lock can also
        // be gone without its upgrade having been closed here: then the time limit tells which ones are over.
        $startedBy = match (true) {
            $stopped instanceof UpgradeLockHolder => $stopped->since,
            $lock->isHeld(CacheEnum::UpgradeLock->value) => null,
            default => CarbonImmutable::now()->subSeconds(RunCapellUpgradeAction::UPGRADE_LOCK_SECONDS),
        };

        if ($startedBy instanceof CarbonImmutable && Schema::hasTable(TableName::resolve('capell_upgrade_runs'))
            && Schema::hasTable(TableName::resolve('capell_upgrade_run_events'))) {
            UpgradeRun::query()
                ->where('status', UpgradeRunStatus::Running)
                ->where('started_at', '<=', $startedBy)
                ->when($ownRunId !== null, static fn (Builder $query): Builder => $query->whereKeyNot($ownRunId))
                ->get()
                ->each(static fn (UpgradeRun $run): UpgradeRun => MarkUpgradeRunFinishedAction::run(
                    run: $run,
                    status: UpgradeRunStatus::Failed,
                    message: (string) __('capell-core::upgrade.lock.run_stopped'),
                ));
        }

        return $stopped;
    }
}
