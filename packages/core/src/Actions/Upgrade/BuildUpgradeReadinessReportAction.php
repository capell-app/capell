<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Actions\AssertQueueConnectionReadyAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Upgrade\UpgradeReadinessCheckData;
use Capell\Core\Data\Upgrade\UpgradeReadinessReportData;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Upgrade\UpgradeReadinessResult;
use Capell\Core\Exceptions\QueueConnectionNotReadyException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class BuildUpgradeReadinessReportAction
{
    use AsFake;
    use AsObject;

    public function handle(): UpgradeReadinessReportData
    {
        /** @var list<UpgradeReadinessCheckData> $checks */
        $checks = [
            $this->databaseConnectivityCheck(),
            $this->operationTablesCheck(),
            $this->queueConnectionCheck(),
            $this->cacheLockCheck(),
            $this->migrationLockPathCheck(),
            ...$this->legacyUpgradeCommandChecks(),
        ];

        $warnings = array_values(collect($checks)
            ->filter(fn (UpgradeReadinessCheckData $check): bool => ! $check->passed && ! $check->blocking)
            ->map(fn (UpgradeReadinessCheckData $check): string => $check->message)
            ->values()
            ->all());

        $errors = array_values(collect($checks)
            ->filter(fn (UpgradeReadinessCheckData $check): bool => ! $check->passed && $check->blocking)
            ->map(fn (UpgradeReadinessCheckData $check): string => $check->message)
            ->values()
            ->all());

        return new UpgradeReadinessReportData(
            result: $errors === [] ? UpgradeReadinessResult::Ready : UpgradeReadinessResult::ManualRequired,
            checks: $checks,
            warnings: $warnings,
            errors: $errors,
        );
    }

    private function operationTablesCheck(): UpgradeReadinessCheckData
    {
        try {
            $tablesExist = Schema::hasTable(TableName::resolve('capell_upgrade_runs')) && Schema::hasTable(TableName::resolve('capell_upgrade_run_events'));
        } catch (Throwable $throwable) {
            return new UpgradeReadinessCheckData(
                key: 'upgrade_operation_tables',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.tables_failed', ['error' => $throwable->getMessage()]),
                blocking: true,
            );
        }

        if (! $tablesExist) {
            return new UpgradeReadinessCheckData(
                key: 'upgrade_operation_tables',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.tables_missing'),
                blocking: true,
            );
        }

        return new UpgradeReadinessCheckData(
            key: 'upgrade_operation_tables',
            passed: true,
            message: (string) __('capell-core::upgrade.readiness.tables_ready'),
        );
    }

    /**
     * The upgrade job runs on the default queue connection, whatever it is named, so the
     * same readiness rules the queued installers use decide whether the web upgrade can run.
     */
    private function queueConnectionCheck(): UpgradeReadinessCheckData
    {
        $connection = Queue::getDefaultDriver();

        try {
            AssertQueueConnectionReadyAction::run($connection);
        } catch (QueueConnectionNotReadyException $queueConnectionNotReadyException) {
            return new UpgradeReadinessCheckData(
                key: 'queue_connection',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.queue_not_ready', ['reason' => $queueConnectionNotReadyException->getMessage()]),
                blocking: true,
            );
        }

        return new UpgradeReadinessCheckData(
            key: 'queue_connection',
            passed: true,
            message: (string) __('capell-core::upgrade.readiness.queue_ready', ['connection' => $connection]),
        );
    }

    private function cacheLockCheck(): UpgradeReadinessCheckData
    {
        try {
            // Read the lock rather than taking it. Acquiring a real lock here, even
            // for a moment, made the readiness report reject the very upgrade it was
            // being asked to clear.
            $lock = resolve(DatabaseUpgradeLock::class);

            if ($lock->isHeld(CacheEnum::UpgradeLock->value)) {
                return new UpgradeReadinessCheckData(
                    key: 'cache_lock',
                    passed: false,
                    message: trim(__('capell-core::upgrade.readiness.coordination_held') . ' ' . $lock->holder(CacheEnum::UpgradeLock->value)?->message()),
                    blocking: true,
                );
            }
        } catch (Throwable $throwable) {
            return new UpgradeReadinessCheckData(
                key: 'cache_lock',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.coordination_failed', ['error' => $throwable->getMessage()]),
                blocking: true,
            );
        }

        return new UpgradeReadinessCheckData(
            key: 'cache_lock',
            passed: true,
            message: (string) __('capell-core::upgrade.readiness.coordination_ready'),
        );
    }

    private function migrationLockPathCheck(): UpgradeReadinessCheckData
    {
        $lockPath = storage_path('framework/cache/capell-database-migrations.lock');

        try {
            File::ensureDirectoryExists(dirname($lockPath));
            $lockFile = fopen($lockPath, 'c');

            if (! is_resource($lockFile)) {
                return new UpgradeReadinessCheckData(
                    key: 'migration_lock_path',
                    passed: false,
                    message: (string) __('capell-core::upgrade.readiness.migration_unopened'),
                    blocking: true,
                );
            }

            fclose($lockFile);
        } catch (Throwable $throwable) {
            return new UpgradeReadinessCheckData(
                key: 'migration_lock_path',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.migration_failed', ['error' => $throwable->getMessage()]),
                blocking: true,
            );
        }

        return new UpgradeReadinessCheckData(
            key: 'migration_lock_path',
            passed: true,
            message: (string) __('capell-core::upgrade.readiness.migration_ready'),
        );
    }

    private function databaseConnectivityCheck(): UpgradeReadinessCheckData
    {
        try {
            DB::connection()->getPdo();
        } catch (Throwable $throwable) {
            return new UpgradeReadinessCheckData(
                key: 'database_connectivity',
                passed: false,
                message: (string) __('capell-core::upgrade.readiness.database_failed', ['error' => $throwable->getMessage()]),
                blocking: true,
            );
        }

        return new UpgradeReadinessCheckData(
            key: 'database_connectivity',
            passed: true,
            message: (string) __('capell-core::upgrade.readiness.database_ready'),
        );
    }

    /** @return list<UpgradeReadinessCheckData> */
    private function legacyUpgradeCommandChecks(): array
    {
        $commands = Artisan::all();

        return array_values(CapellCore::getPackages()
            ->map(fn (PackageData $package): ?UpgradeReadinessCheckData => $this->legacyUpgradeCommandCheck($package, $commands))
            ->filter()
            ->values()
            ->all());
    }

    /**
     * @param  array<string, mixed>  $commands
     */
    private function legacyUpgradeCommandCheck(PackageData $package, array $commands): ?UpgradeReadinessCheckData
    {
        $command = $package->getUpgradeCommand();

        if (! is_string($command) || $command === '') {
            return null;
        }

        $commandName = str($command)->before(' ')->trim()->toString();

        // A declared command that is not registered is skipped by the upgrade run, so there is nothing
        // for the person upgrading to act on.
        if (! array_key_exists($commandName, $commands)) {
            return null;
        }

        return new UpgradeReadinessCheckData(
            key: 'legacy_upgrade_command:' . $package->name,
            passed: false,
            message: (string) __('capell-core::upgrade.readiness.older_step', ['package' => $package->shortName ?? str($package->name)->afterLast('/')->headline()->toString()]),
        );
    }
}
