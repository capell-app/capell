<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Extensions\Actions;

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Extensions\MarketplacePackageStatus;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Shown on the Extensions page while the Capell Marketplace package is missing: explains the one-off server steps
 * that let people find and install extensions from this page.
 */
final class MarketplaceSetupGuideAction
{
    public const string NAME = 'marketplaceSetupGuide';

    public static function make(): Action
    {
        return Action::make(self::NAME)
            ->label(__('capell-admin::button.get_more_extensions'))
            ->icon(Heroicon::OutlinedShoppingBag)
            ->color('primary')
            ->visible(fn (): bool => ExtensionsPage::canManageExtensions() && ! resolve(MarketplacePackageStatus::class)->isInstalled())
            ->modalHeading(__('capell-admin::heading.marketplace_setup_guide'))
            ->modalDescription(__('capell-admin::generic.marketplace_setup_guide_description'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::button.close'))
            ->schema([
                self::command('marketplace_setup_require', __('capell-admin::generic.marketplace_setup_require'), 'composer require ' . MarketplacePackageStatus::PACKAGE),
                self::command('marketplace_setup_install', __('capell-admin::generic.marketplace_setup_install'), 'php artisan capell:extension-install ' . MarketplacePackageStatus::PACKAGE),
                // The worker reads its settings when it starts, so the .env line and the settings reload come first.
                self::command('marketplace_setup_server_tooling', __('capell-admin::generic.marketplace_setup_server_tooling'), 'CAPELL_SERVER_SIDE_TOOLING=true'),
                self::command('marketplace_setup_reload', __('capell-admin::generic.marketplace_setup_reload'), 'php artisan config:clear'),
                self::command('marketplace_setup_worker', __('capell-admin::generic.marketplace_setup_worker'), 'php artisan queue:work --queue=capell-marketplace'),
                TextEntry::make('marketplace_setup_after')
                    ->hiddenLabel()
                    ->state(__('capell-admin::generic.marketplace_setup_guide_after')),
            ])
            ->extraModalFooterActions([
                Action::make('browseMarketplaceWebsite')
                    ->label(__('capell-admin::button.browse_extensions_on_capell'))
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(rtrim((string) config('capell.marketplace_web_url', 'https://capell.app'), '/') . '/marketplace', shouldOpenInNewTab: true),
            ]);
    }

    private static function command(string $key, string $label, string $command): TextEntry
    {
        return TextEntry::make($key)
            ->label($label)
            ->state($command)
            ->fontFamily(FontFamily::Mono)
            ->copyable()
            ->copyMessage(__('capell-admin::message.copied'));
    }
}
