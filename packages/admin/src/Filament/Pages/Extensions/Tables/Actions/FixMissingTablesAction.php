<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Extensions\Tables\Actions;

use Capell\Admin\Actions\Extensions\RunPendingMigrationsAction;
use Capell\Admin\Filament\Pages\Extensions\Tables\ExtensionRecord;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * One fix for "database tables are missing": run the migrations here when the
 * site allows it, otherwise show the command to run on the server, with a copy
 * button.
 */
final class FixMissingTablesAction
{
    public static function make(): Action
    {
        return Action::make('fixMissingTables')
            ->label(fn (): string => RunPendingMigrationsAction::isAllowed()
                ? __('capell-admin::button.run_migrations')
                : __('capell-admin::button.how_to_fix'))
            ->icon(Heroicon::OutlinedWrench)
            ->color('warning')
            ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
            ->visible(fn (?array $record): bool => ExtensionsPage::canManageExtensions() && self::hasMissingTables($record ?? []))
            ->modalHeading(__('capell-admin::generic.extension_missing_tables_heading'))
            ->modalDescription(fn (): string => RunPendingMigrationsAction::isAllowed()
                ? __('capell-admin::generic.extension_missing_tables_run_here')
                : __('capell-admin::generic.extension_missing_tables_run_on_server'))
            ->modalIcon(Heroicon::OutlinedWrench)
            ->modalWidth('md')
            ->schema(fn (): array => RunPendingMigrationsAction::isAllowed() ? [] : [
                TextEntry::make('command')
                    ->hiddenLabel()
                    ->state(RunPendingMigrationsAction::COMMAND)
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage(__('capell-admin::message.copied')),
            ])
            ->modalSubmitAction(fn (Action $action): Action|false => RunPendingMigrationsAction::isAllowed() ? $action : false)
            ->modalSubmitActionLabel(__('capell-admin::button.run_migrations'))
            ->modalCancelActionLabel(fn (): string => RunPendingMigrationsAction::isAllowed()
                ? __('filament-actions::modal.actions.cancel.label')
                : __('capell-admin::button.close'))
            ->action(function (array $record, Component $livewire): void {
                abort_unless(ExtensionsPage::canManageExtensions() && RunPendingMigrationsAction::isAllowed(), 403);

                $failure = RunPendingMigrationsAction::run();

                if ($failure !== null) {
                    Notification::make('extension-migrations-failed')
                        ->title(__('capell-admin::message.extension_migrations_failed'))
                        ->body($failure)
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make('extension-migrations-ran')
                    ->title(__('capell-admin::message.extension_migrations_ran', ['extension' => ExtensionRecord::label($record)]))
                    ->success()
                    ->send();

                ExtensionRecord::refreshTable($livewire);
            });
    }

    /** @param array<string, mixed> $record */
    public static function hasMissingTables(array $record): bool
    {
        return is_array($record['missingRequiredTables'] ?? null) && $record['missingRequiredTables'] !== [];
    }
}
