<?php

declare(strict_types=1);

namespace Capell\Marketplace\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\SettingsSectionEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Marketplace\Actions\UpdateMarketplaceSettingsAction;
use Capell\Marketplace\Enums\MarketplacePermission;
use Capell\Marketplace\Filament\Actions\ConnectMarketplaceAccountAction;
use Capell\Marketplace\Filament\Actions\MarketplaceConnectionFormModel;
use Capell\Marketplace\Filament\Actions\RunMarketplaceHeartbeatAction;
use Capell\Marketplace\Filament\Settings\MarketplaceSettingsSchema;
use Capell\Marketplace\Filament\Support\MarketplaceCatalogueRecordProvider;
use Capell\Marketplace\Settings\MarketplaceSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Override;

final class MarketplacePage extends Page implements HasActions
{
    use HasCapellPageShield;
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ShoppingBag;

    protected static ?string $slug = 'extensions/marketplace';

    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'capell-marketplace::filament.pages.marketplace';

    #[Override]
    public static function canAccess(): bool
    {
        if (ExtensionsPage::canAccess()) {
            return true;
        }

        return CapellAbility::allows(MarketplacePermission::ViewMarketplacePage->value);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-marketplace::navigation.extensions_marketplace');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    /** @return array{section: string, about: string} how the Settings screen lists this screen */
    public static function settingsScreen(): array
    {
        return ['section' => SettingsSectionEnum::Extensions->value, 'about' => (string) __('capell-marketplace::navigation.extensions_marketplace_about')];
    }

    #[Override]
    public function getTitle(): string
    {
        return __('capell-marketplace::navigation.extensions_marketplace');
    }

    #[Override]
    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function marketplaceConnection(): MarketplaceConnectionFormModel
    {
        return resolve(MarketplaceConnectionFormModel::class);
    }

    /**
     * Mounted from the status banner's Set up account button, so the page header does not show a second one.
     */
    public function connectMarketplaceAccountAction(): Action
    {
        return ConnectMarketplaceAccountAction::make($this->marketplaceConnection());
    }

    public function mount(): void
    {
        resolve(MarketplaceCatalogueRecordProvider::class)->queueDefaultWarm(includeLocalExtensionState: ExtensionsPage::canAccess());
    }

    #[Override]
    public function getBreadcrumbs(): array
    {
        return [
            ExtensionsPage::getUrl() => (string) __('capell-marketplace::marketplace.operations.extensions'),
            self::getNavigationLabel(),
        ];
    }

    /**
     * Setting up an account is offered by the status banner, not here, so the
     * header holds only one menu of secondary destinations and occasional tasks.
     *
     * @return array<int, Action|ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        $connection = $this->marketplaceConnection();

        return [
            ActionGroup::make([
                Action::make('ownerContactSettings')
                    ->label(__('capell-marketplace::settings.title'))
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->slideOver()
                    ->modalWidth(Width::ScreenLarge)
                    ->modalHeading(__('capell-marketplace::settings.title'))
                    ->modalDescription(__('capell-marketplace::settings.owner_contact_description'))
                    ->visible(fn (): bool => ExtensionsPage::canManageExtensions())
                    ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
                    ->schema(fn (Schema $schema): array => MarketplaceSettingsSchema::make($schema))
                    ->fillForm(fn (): array => resolve(MarketplaceSettings::class)->toArray())
                    ->action(function (array $data): void {
                        abort_unless(ExtensionsPage::canManageExtensions(), 403);

                        UpdateMarketplaceSettingsAction::run($data);

                        Notification::make('marketplace-settings-saved')
                            ->title(__('capell-marketplace::settings.settings_saved'))
                            ->success()
                            ->send();
                    }),
                RunMarketplaceHeartbeatAction::make($connection),
                Action::make('extensions')
                    ->label((string) __('capell-marketplace::marketplace.operations.extensions'))
                    ->icon(ExtensionsPage::getNavigationIcon())
                    ->visible(fn (): bool => ExtensionsPage::canAccess())
                    ->url(ExtensionsPage::getUrl()),
                Action::make('packageOperations')
                    ->label(MarketplacePackageOperationsPage::getNavigationLabel())
                    ->icon(MarketplacePackageOperationsPage::getNavigationIcon())
                    ->visible(fn (): bool => MarketplacePackageOperationsPage::canAccess())
                    ->url(MarketplacePackageOperationsPage::getUrl()),
                Action::make('purchases')
                    ->label(MarketplacePurchasesPage::getNavigationLabel())
                    ->icon(MarketplacePurchasesPage::getNavigationIcon())
                    ->visible(fn (): bool => MarketplacePurchasesPage::canAccess())
                    ->url(MarketplacePurchasesPage::getUrl()),
            ])
                ->label(__('capell-marketplace::marketplace.page.more_actions'))
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->tooltip(__('capell-marketplace::marketplace.page.more_actions'))
                ->color('gray')
                ->button(),
        ];
    }
}
