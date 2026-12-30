<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Extensions\Tables\Actions;

use Capell\Admin\Actions\Extensions\DescribeExtensionAccessAction;
use Capell\Admin\Actions\Extensions\PrepareInstalledExtensionReloadAction;
use Capell\Admin\Actions\Extensions\PutExtensionFilesInPlaceForOwnerAction;
use Capell\Admin\Filament\Pages\Extensions\Tables\ExtensionRecord;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Actions\Extensions\InstallAndSetUpExtensionAction;
use Capell\Core\Actions\Permissions\SyncAdminPermissionsAfterExtensionInstallAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;
use Throwable;

final class InstallExtensionAction
{
    public static function make(): Action
    {
        return Action::make('installExtension')
            ->label(__('capell-admin::button.install_extension'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('primary')
            ->button()
            ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
            ->visible(fn (array $record): bool => ExtensionsPage::canManageExtensions()
                && ($record['installed'] ?? false) === false
                && ($record['core'] ?? false) === false
                && ExtensionRecord::canInstall($record))
            ->action(function (array $record, Component $livewire): void {
                abort_unless(ExtensionsPage::canManageExtensions(), 403);

                ExtensionRecord::rememberTablePosition($record, $livewire);

                $package = ExtensionRecord::resolvePackage($record);

                if (! $package instanceof PackageData) {
                    return;
                }

                try {
                    $added = AddedExtensionsData::before([$package]);
                    $unfinished = InstallAndSetUpExtensionAction::run($package);
                    $sync = SyncAdminPermissionsAfterExtensionInstallAction::run($added);
                    PrepareInstalledExtensionReloadAction::run();
                } catch (Throwable $throwable) {
                    Notification::make('extension-install-failed')
                        ->title(__('capell-admin::message.extension_install_failed', [
                            'extension' => ExtensionRecord::label($record),
                        ]))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                if ($unfinished !== null) {
                    Notification::make('extension-setup-unfinished')
                        ->title(__('capell-admin::message.extension_install_failed', ['extension' => ExtensionRecord::label($record)]))
                        ->body($unfinished)
                        ->warning()
                        ->persistent()
                        ->send();
                } else {
                    Notification::make('extension-installed')
                        ->title(__('capell-admin::message.extension_installed', [
                            'extension' => ExtensionRecord::label($record),
                        ]))
                        ->body(trim(__('capell-admin::message.extension_installed_body') . ' ' . e(DescribeExtensionAccessAction::run($sync->access) ?? '')))
                        ->success()
                        ->send();
                }

                if (! $sync->synced) {
                    Notification::make('extension-permissions-sync-failed')
                        ->title(__('capell-admin::message.extension_permissions_sync_failed', ['extension' => ExtensionRecord::label($record)]))
                        ->body(__('capell-admin::message.extension_permissions_sync_failed_body', ['command' => SyncAdminPermissionsAfterExtensionInstallAction::recoveryCommand($added)]))
                        ->warning()
                        ->persistent()
                        ->send();
                }

                PutExtensionFilesInPlaceForOwnerAction::run();

                $livewire->redirect(ExtensionsPage::getUrl(), navigate: false);
            });
    }
}
