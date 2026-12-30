<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Extensions\Tables\Actions;

use Capell\Admin\Actions\Extensions\UninstallExtensionPackagesAction;
use Capell\Admin\Data\Extensions\ExtensionPackageUninstallResultData;
use Capell\Admin\Data\Extensions\ExtensionRemovalRequestData;
use Capell\Admin\Filament\Pages\Extensions\Tables\ExtensionRecord;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Extensions\ExtensionDataDeletionReport;
use Capell\Admin\Support\Extensions\ExtensionRemovalRouter;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Actions\DeleteExtensionDataAction;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Data\PackageData;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;
use Throwable;

final class DeleteExtensionAction
{
    public static function make(): Action
    {
        return Action::make('deleteExtension')
            ->label(__('capell-admin::button.delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => __('capell-admin::generic.delete_extension_heading', [
                'extension' => (string) ($record['label'] ?? $record['packageName'] ?? ''),
            ]))
            ->modalDescription(__('capell-admin::generic.delete_extension_description'))
            ->modalSubmitActionLabel(__('capell-admin::button.delete'))
            ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
            ->visible(fn (array $record): bool => ExtensionRecord::canDelete($record))
            ->action(function (array $record, Component $livewire): void {
                abort_unless(ExtensionsPage::canManageExtensions(), 403);

                ExtensionRecord::rememberTablePosition($record, $livewire);

                $package = ExtensionRecord::resolvePackage($record);

                if (! $package instanceof PackageData) {
                    return;
                }

                $installed = ($record['installed'] ?? false) === true;
                $availability = ExtensionRecord::resolveUninstallAvailability($record);

                if ($installed && ! $availability->canRun) {
                    return;
                }

                // Asked before anything is torn down, because the queued and
                // manual answers replace this whole method rather than a step
                // inside it.
                if (! ExtensionRemovalRouter::shouldRemoveInRequest(
                    new ExtensionRemovalRequestData(
                        composerName: $package->name,
                        packageNames: $installed ? $availability->uninstallPackageNames : [$package->name],
                        deletePackage: true,
                        deleteData: true,
                        extensionSlug: (string) ($record['slug'] ?? ''),
                        extensionName: ExtensionRecord::label($record),
                        kind: (string) ($record['kind'] ?? 'plugin'),
                        runLifecycle: $installed,
                    ),
                    ExtensionRecord::label($record),
                )) {
                    return;
                }

                $dataReport = new ExtensionDataDeletionReport;

                if ($installed) {
                    $uninstallResult = UninstallExtensionPackagesAction::run(
                        $availability->uninstallPackageNames,
                        deletePackage: false,
                        deleteData: true,
                        requiresServerSideTooling: true,
                        dataReport: $dataReport,
                    );

                    if (! $uninstallResult->successful) {
                        self::sendUninstallFailedNotification($uninstallResult, $record);

                        return;
                    }
                } else {
                    try {
                        DeleteExtensionDataAction::run($package, $dataReport->recorderFor($package->name));
                    } catch (Throwable $throwable) {
                        self::sendRemovalFailedNotification($package, $dataReport->before(FailureReason::of($throwable)->sentence), $record);

                        return;
                    }
                }

                try {
                    // Unattended Composer write driven by an HTTP request, so it
                    // is gated by CAPELL_SERVER_SIDE_TOOLING exactly as a
                    // web-triggered install is.
                    RemovePackageAction::run($package->name, requiresServerSideTooling: true);
                } catch (Throwable $throwable) {
                    self::sendRemovalFailedNotification($package, $dataReport->before(FailureReason::of($throwable)->sentence), $record);

                    return;
                }

                Notification::make('extension-deleted')
                    ->title(__('capell-admin::message.extension_deleted', [
                        'extension' => ExtensionRecord::label($record),
                    ]))
                    ->body($dataReport->after((string) __('capell-admin::message.extension_deleted_body')))
                    ->success()
                    ->send();

                ExtensionRecord::refreshTable($livewire);
            });
    }

    /** @param array<string, mixed> $record */
    private static function sendRemovalFailedNotification(PackageData $package, string $message, array $record): void
    {
        self::sendUninstallFailedNotification(
            ExtensionPackageUninstallResultData::failed(
                packageName: $package->name,
                failureMessage: $message,
                uninstalledPackageNames: [],
            ),
            $record,
        );
    }

    /** @param array<string, mixed> $record */
    private static function sendUninstallFailedNotification(ExtensionPackageUninstallResultData $result, array $record): void
    {
        $failedRecord = $result->failedPackageName === null
            ? $record
            : ExtensionRecord::recordForPackageName($result->failedPackageName, $record);

        Notification::make('extension-uninstall-failed')
            ->title(__('capell-admin::message.extension_uninstall_failed', [
                'extension' => ExtensionRecord::label($failedRecord),
            ]))
            ->body($result->failureMessage ?? '')
            ->danger()
            ->send();
    }
}
