<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Navigation;

use Capell\Admin\Enums\NavigationGroupEnum;
use Filament\Pages\Page;
use Override;

/** A package screen that says where the Settings screen lists it, and what it is for. */
final class VendorAskingForWebAddressesPage extends Page
{
    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'capell-admin::components.pages.recovery-center-stub';

    /** @return array{section: string, about: string, words: string} */
    public static function settingsScreen(): array
    {
        return ['section' => 'web_addresses', 'about' => 'Short addresses for posters and leaflets', 'words' => 'vanity urls'];
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return 'Short links';
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Website;
    }

    #[Override]
    public static function getNavigationUrl(): string
    {
        return '/admin/short-links';
    }
}
