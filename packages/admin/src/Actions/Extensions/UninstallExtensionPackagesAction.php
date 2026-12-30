<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Data\Extensions\ExtensionPackageUninstallResultData;
use Capell\Admin\Support\Extensions\ExtensionDataDeletionReport;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Facades\CapellCore;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static ExtensionPackageUninstallResultData run(list<string> $packageNames, bool $deletePackage, bool $deleteData, bool $requiresServerSideTooling = false, ?ExtensionDataDeletionReport $dataReport = null)
 */
final class UninstallExtensionPackagesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $packageNames
     * @param  bool  $requiresServerSideTooling  Whether the Composer removal a
     *                                           `deletePackage` uninstall triggers is an unattended write driven by
     *                                           an HTTP request. The panel passes true; a console caller does not.
     * @param  ExtensionDataDeletionReport|null  $dataReport  Collects what became of the data. A failure message already has it.
     */
    public function handle(
        array $packageNames,
        bool $deletePackage,
        bool $deleteData,
        bool $requiresServerSideTooling = false,
        ?ExtensionDataDeletionReport $dataReport = null,
    ): ExtensionPackageUninstallResultData {
        $dataReport ??= new ExtensionDataDeletionReport;
        $uninstalledPackageNames = [];

        foreach ($packageNames as $packageName) {
            if (! CapellCore::hasPackage($packageName)) {
                continue;
            }

            try {
                UninstallPackageAction::run(
                    CapellCore::getPackage($packageName),
                    delete: $deletePackage,
                    deleteData: $deleteData,
                    requiresServerSideTooling: $requiresServerSideTooling,
                    onDataDeletion: $dataReport->recorderFor($packageName),
                );
            } catch (Throwable $throwable) {
                return ExtensionPackageUninstallResultData::failed(
                    packageName: $packageName,
                    failureMessage: $dataReport->before(FailureReason::of($throwable)->sentence),
                    uninstalledPackageNames: $uninstalledPackageNames,
                );
            }

            $uninstalledPackageNames[] = $packageName;
        }

        return ExtensionPackageUninstallResultData::success($uninstalledPackageNames);
    }
}
