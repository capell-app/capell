<?php

declare(strict_types=1);

namespace Capell\Marketplace\Bridges;

use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Bridges\AbstractAdminBridge;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Marketplace\Actions\BuildMarketplaceInstallOperationsSummaryAction;
use Capell\Marketplace\Filament\Actions\ConnectMarketplaceAccountAction;
use Capell\Marketplace\Filament\Actions\CreateMarketplaceAccountAction;
use Capell\Marketplace\Filament\Actions\MarketplaceConnectionFormModel;
use Capell\Marketplace\Filament\Actions\MarketplaceInstallOperationsAction;
use Capell\Marketplace\Filament\Actions\OpenMarketplaceAction;
use Capell\Marketplace\Filament\Extenders\MarketplaceExtensionsPageExtender;
use Capell\Marketplace\Filament\Extenders\SiteLicenceNoticePanelExtender;
use Capell\Marketplace\Filament\Extenders\ThemeMarketplaceHeaderActionExtender;
use Capell\Marketplace\Filament\Pages\MarketplaceExtensionDetailPage;
use Capell\Marketplace\Filament\Pages\MarketplacePackageOperationsPage;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Filament\Pages\MarketplacePurchasesPage;
use Capell\Marketplace\Filament\Pages\ThemeExtensionPage;
use Capell\Marketplace\Filament\Settings\MarketplaceSettingsSchema;
use Capell\Marketplace\Filament\Support\MarketplaceCatalogueRecordProvider;
use Capell\Marketplace\Filament\Widgets\MarketplaceCommercialWarningFilamentWidget;
use Capell\Marketplace\Filament\Widgets\MarketplacePackageOperationsAlertFilamentWidget;
use Capell\Marketplace\Providers\MarketplaceServiceProvider;
use Capell\Marketplace\Settings\MarketplaceSettings;
use Capell\Marketplace\Support\MarketplaceExtensionRemovalCoordinator;
use Capell\Marketplace\Support\PendingMarketplaceThemeInstallProvider;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;
use Filament\Support\Icons\Heroicon;
use Override;

final class MarketplaceAdminBridge extends AbstractAdminBridge
{
    #[Override]
    public function isEnabled(AdminBridgeContextData $context): bool
    {
        return (bool) config('capell-marketplace.enabled', true);
    }

    public function register(AdminBridgeRegistrar $registrar, AdminBridgeContextData $context): void
    {
        $registrar->panelExtender(SiteLicenceNoticePanelExtender::class);
        $registrar->settingsClass(MarketplaceSettings::group(), MarketplaceSettings::class);
        $registrar->settingsMetadata(new SettingsGroupMetadata(
            group: MarketplaceSettings::group(),
            label: 'capell-marketplace::settings.title',
            icon: Heroicon::OutlinedCog6Tooth,
            navigationGroup: 'settings',
            navigationSort: 93,
            packageName: MarketplaceServiceProvider::$packageName,
        ));
        $registrar->settingsSchema(MarketplaceSettings::group(), MarketplaceSettingsSchema::class);
        $registrar->extensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: MarketplaceServiceProvider::$packageName,
            label: 'capell-marketplace::settings.title',
            settingsGroup: MarketplaceSettings::group(),
            icon: Heroicon::OutlinedCog6Tooth,
        ));

        $registrar->page(MarketplacePage::class);
        $registrar->page(MarketplaceExtensionDetailPage::class);
        $registrar->page(MarketplacePackageOperationsPage::class);
        $registrar->page(MarketplacePurchasesPage::class);
        $registrar->page(ThemeExtensionPage::class);
        $registrar->filamentDashboardWidget(
            MarketplaceCommercialWarningFilamentWidget::class,
            DashboardEnum::Main,
        );
        $registrar->filamentDashboardWidget(
            MarketplacePackageOperationsAlertFilamentWidget::class,
            DashboardEnum::Main,
        );

        $registrar->extensionsPageExtender(MarketplaceExtensionsPageExtender::class);
        $registrar->extensionCatalogueMetadataProvider(MarketplaceCatalogueRecordProvider::class);
        $registrar->resourceHeaderActionExtender(ThemeMarketplaceHeaderActionExtender::class);
        $registrar->pendingThemeInstallProvider(PendingMarketplaceThemeInstallProvider::class);
        // Replaces the panel's in-request removal with the queued pipeline.
        // Registered here rather than bound by admin, because admin must not
        // know this class exists.
        $registrar->extensionRemovalCoordinator(MarketplaceExtensionRemovalCoordinator::class);

        $registrar->zone(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardContentBefore,
            key: 'capell-marketplace.waits-for-upgrade',
            resolver: static fn (): array => [
                Callout::make((string) __('capell-marketplace::marketplace.waits_for_upgrade.heading'))
                    ->description((string) __('capell-marketplace::marketplace.waits_for_upgrade.body'))
                    ->warning(),
            ],
            visibility: static fn (): bool => BuildMarketplaceInstallOperationsSummaryAction::run()->waitsForUpgrade,
            owner: MarketplaceServiceProvider::$packageName,
            source: self::class,
        ));

        $registrar->extensionsPageHeaderAction(
            fn (): Action => OpenMarketplaceAction::make(resolve(MarketplaceConnectionFormModel::class)),
            'capell-marketplace.open-marketplace',
        );
        $registrar->extensionsPageHeaderAction(
            fn (): Action => MarketplaceInstallOperationsAction::make(),
            'capell-marketplace.install-operations',
        );
        $registrar->extensionsPageHeaderActionGroupAction(
            fn (): Action => ConnectMarketplaceAccountAction::make(resolve(MarketplaceConnectionFormModel::class)),
            'capell-marketplace.connect-account',
        );
        $registrar->extensionsPageHeaderActionGroupAction(
            fn (): Action => CreateMarketplaceAccountAction::make(resolve(MarketplaceConnectionFormModel::class)),
            'capell-marketplace.create-account',
        );
        $registrar->extensionsPageTableAction(
            fn (ExtensionsPage $page): Action => OpenMarketplaceAction::make(resolve(MarketplaceConnectionFormModel::class))
                ->label(function (mixed $livewire): string {
                    $search = $livewire instanceof ExtensionsPage ? $livewire->extensionTableSearchTerm() : null;

                    return filled($search)
                        ? (string) __('capell-marketplace::marketplace.marketplace.search_marketplace_for', ['search' => $search])
                        : (string) __('capell-marketplace::marketplace.marketplace.install_from_marketplace');
                })
                ->button(),
            'capell-marketplace.search-marketplace',
        );
    }
}
