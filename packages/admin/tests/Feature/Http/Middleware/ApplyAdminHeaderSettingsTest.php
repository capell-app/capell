<?php

declare(strict_types=1);

use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Http\Middleware\ApplyAdminHeaderSettings;
use Capell\Admin\Settings\AdminSettings;
use Filament\Enums\GlobalSearchPosition;
use Filament\Facades\Filament;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Panel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Panels made here, not the registered admin panel, so no other test sees the search settings these change.
function adminPanelWithSidebarSearch(): Panel
{
    return Panel::make()->id('header-settings-panel')->topbar()->globalSearch(DefaultGlobalSearchProvider::class, GlobalSearchPosition::Sidebar);
}

afterEach(function (): void {
    Filament::setCurrentPanel('admin');
});

function applyHeaderSettingsTo(Panel $panel, bool $searchOn): void
{
    $settings = AdminSettings::instance();
    $settings->header_items = [AdminHeaderItemEnum::Search->value => $searchOn];
    $settings->save();

    app()->forgetInstance(AdminSettings::class);

    Filament::setCurrentPanel($panel);
    (new ApplyAdminHeaderSettings)->handle(Request::create('/admin'), fn (): Response => new Response);
}

it('restores the configured search provider and position when search is switched back on', function (): void {
    $admin = adminPanelWithSidebarSearch();

    applyHeaderSettingsTo($admin, searchOn: false);

    expect($admin->getGlobalSearchProvider())->toBeNull();

    applyHeaderSettingsTo($admin, searchOn: true);

    expect($admin->getGlobalSearchProvider())->toBeInstanceOf(DefaultGlobalSearchProvider::class)
        ->and($admin->getGlobalSearchPosition())->toBe(GlobalSearchPosition::Sidebar);
});

it('leaves a second panel with its own search configuration', function (): void {
    $admin = adminPanelWithSidebarSearch();
    $second = Panel::make()->id('second-panel')->topbar()->globalSearch(DefaultGlobalSearchProvider::class, GlobalSearchPosition::Topbar);

    applyHeaderSettingsTo($admin, searchOn: false);

    expect($second->getGlobalSearchProvider())->toBeInstanceOf(DefaultGlobalSearchProvider::class)
        ->and($second->getGlobalSearchPosition())->toBe(GlobalSearchPosition::Topbar);

    applyHeaderSettingsTo($second, searchOn: true);
    applyHeaderSettingsTo($admin, searchOn: true);

    // Each panel gets its own configuration back, not the one the middleware saw first.
    expect($second->getGlobalSearchPosition())->toBe(GlobalSearchPosition::Topbar)
        ->and($admin->getGlobalSearchPosition())->toBe(GlobalSearchPosition::Sidebar);
});
