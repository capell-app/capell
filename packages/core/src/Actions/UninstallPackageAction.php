<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\RuntimeRefresh\ForgetRoutesOfInactivePackageAction;
use Capell\Core\Actions\RuntimeRefresh\RestartQueueWorkersAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Enums\ListenerEnum;
use Capell\Core\Events\PackageUninstalled;
use Capell\Core\Exceptions\PackageCacheRebuildException;
use Capell\Core\Exceptions\PackageMigrationCleanupException;
use Capell\Core\Exceptions\PackageUninstallRefusedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\ActiveThemeUninstallGuard;
use Capell\Core\Support\Packages\PackageLifecycleRunner;
use Closure;
use Exception;
use Illuminate\Support\Facades\Event;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static void run(PackageData $package, bool $delete = false, bool $deleteData = false, bool $requiresServerSideTooling = false, ?Closure $onDataDeletion = null)
 */
class UninstallPackageAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  bool  $delete  Whether Composer removes the package files too. It says nothing about the data.
     * @param  bool  $deleteData  Whether the extension's data goes. Without it the data stays, whatever else is removed.
     * @param  (Closure(ExtensionDataDeletionEnum): void)|null  $onDataDeletion  Told when deleting data begins and how it ended.
     * @param  bool  $requiresServerSideTooling  Whether the Composer removal this
     *                                           uninstall may trigger is an unattended write driven by an HTTP
     *                                           request. A property of the call site rather than of the removal:
     *                                           the admin panel passes true, `capell:extension-uninstall` — which an
     *                                           operator runs directly in a terminal — leaves it false.
     */
    public static function handle(
        PackageData $package,
        bool $delete = false,
        bool $deleteData = false,
        bool $requiresServerSideTooling = false,
        ?Closure $onDataDeletion = null,
    ): void {
        if (! $package->isInstalled()) {
            throw new Exception(sprintf("Plugin '%s' is not installed.", $package->name));
        }

        // Prevent uninstall if other installed packages depend on this one
        if (! CapellCore::canUninstallPackage($package->name)) {
            throw PackageUninstallRefusedException::neededBy(
                $package->name,
                array_values(CapellCore::getDependentInstalledPackages($package->name)->map(static fn (PackageData $dependent): string => $dependent->name)->all()),
            );
        }

        new ActiveThemeUninstallGuard()->assert($package);

        $retryCommand = 'php artisan capell:extension-uninstall ' . $package->name
            // The command deletes the data with the package, which somebody who keeps it must not be told to run.
            . match (true) {
                $delete && $deleteData => ' --delete-package',
                $deleteData => ' --delete-data',
                $delete => ' && composer remove ' . $package->name,
                default => '',
            };
        // Reject known permission failures without changing files. Hooks still
        // need the published migrations, and a failing hook must leave them intact.
        self::runMigrationCleanup($package, $retryCommand, dryRun: true);

        resolve(PackageLifecycleRunner::class)->run(
            package: $package,
            phase: 'uninstall',
            command: null,
            actionClass: $package->getUninstallAction(),
            arguments: [],
            allowLegacyCommand: false,
        );

        // Check the real result too: filesystem state can change after preflight.
        self::runMigrationCleanup($package, $retryCommand, dryRun: false);

        if ($delete && $package->getKind() === 'bundle') {
            try {
                RemovePackageAction::run($package->name, requiresServerSideTooling: $requiresServerSideTooling);
            } catch (PackageCacheRebuildException $exception) {
                // The package is gone, so what was asked for its data and its record happen before this is reported.
                self::deleteDataAndFinalize($package, $deleteData, $onDataDeletion);

                throw $exception;
            }

            self::deleteDataAndFinalize($package, $deleteData, $onDataDeletion);

            return;
        }

        self::deleteDataAndFinalize($package, $deleteData, $onDataDeletion);

        if ($delete) {
            RemovePackageAction::run($package->name, requiresServerSideTooling: $requiresServerSideTooling);
        }
    }

    private static function runMigrationCleanup(PackageData $package, string $retryCommand, bool $dryRun): void
    {
        $cleanup = DeletePackageMigrationsAction::run($package, dryRun: $dryRun);

        if ($cleanup['blocked'] > 0) {
            throw new PackageMigrationCleanupException($cleanup['blockedPaths'], $retryCommand);
        }
    }

    private static function deleteDataAndFinalize(PackageData $package, bool $deleteData, ?Closure $onDataDeletion): void
    {
        if ($deleteData) {
            DeleteExtensionDataAction::run($package, $onDataDeletion);
        }

        self::finalizeUninstall($package);
    }

    private static function finalizeUninstall(PackageData $package): void
    {
        CapellCore::markPackageUninstalled($package->name);
        RestartQueueWorkersAction::run();

        try {
            ForgetRoutesOfInactivePackageAction::run();
        } finally {
            // The package is off either way, so everybody who tidies up after it still has to hear.
            CapellCore::clearCachedComponents();
            CapellCore::subscriberManager()->notifySubscribers(ListenerEnum::PackageUninstalled, $package);
            Event::dispatch(new PackageUninstalled($package));
        }
    }
}
