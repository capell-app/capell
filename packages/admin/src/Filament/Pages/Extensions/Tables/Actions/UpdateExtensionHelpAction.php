<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Extensions\Tables\Actions;

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Upgrade\ComposerUpdateCommand;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;

/**
 * Updates go through Composer on the server, so the panel shows the one
 * command to run, with a copy button.
 */
final class UpdateExtensionHelpAction
{
    public static function make(): Action
    {
        return Action::make('updateExtension')
            ->label(fn (array $record): string => __('capell-admin::button.update_extension_to', [
                'version' => (string) ($record['latestVersion'] ?? ''),
            ]))
            ->icon(Heroicon::OutlinedArrowUpCircle)
            ->color('primary')
            ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
            ->visible(fn (?array $record): bool => ExtensionsPage::canManageExtensions()
                && ($record['installed'] ?? false) === true
                && ($record['updateAvailable'] ?? false) === true)
            ->modalHeading(__('capell-admin::generic.extension_update_heading'))
            ->modalDescription(__('capell-admin::generic.extension_update_on_server'))
            ->modalWidth('md')
            ->schema(fn (array $record): array => [
                TextEntry::make('command')
                    ->hiddenLabel()
                    ->state(self::command($record))
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage(__('capell-admin::message.copied')),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::button.close'));
    }

    /** @param array<string, mixed> $record */
    public static function command(array $record): string
    {
        $package = $record['packageName'] ?? null;

        // On a production site Laravel asks first, with No already chosen, so the command to copy says --force.
        return ComposerUpdateCommand::for(is_string($package) ? [$package] : []) . ' && php artisan capell:upgrade --force';
    }
}
