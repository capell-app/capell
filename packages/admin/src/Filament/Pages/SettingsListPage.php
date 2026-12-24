<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Navigation\BuildSettingsScreensAction;
use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Override;

/**
 * The list of screens at the top of Settings, for people who may not open Settings itself. It holds
 * only the screens they may open, changes nothing and needs no permission: with nothing to list,
 * nobody can open it.
 */
final class SettingsListPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Cog6Tooth;

    protected static ?string $slug = 'settings-list';

    // AdminNavigationOrganiser adds this link itself, only for someone who has no Settings link.
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'capell-admin::filament.pages.settings-list';

    #[Override]
    public static function canAccess(): bool
    {
        return BuildSettingsScreensAction::run() !== [];
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.settings');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::settings_screens.list_subheading');
    }

    /** @return array{groups: list<SettingsHubGroupData>} */
    #[Override]
    protected function getViewData(): array
    {
        return ['groups' => BuildSettingsScreensAction::run()];
    }
}
