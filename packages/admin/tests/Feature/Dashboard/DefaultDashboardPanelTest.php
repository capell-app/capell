<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Fixtures\Widgets\DefaultDashboardPanelWidget;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    DefaultDashboardPanelWidget::$allowed = true;
    CapellAdmin::registerDefaultDashboardPanel(DefaultDashboardPanelWidget::class);
});

it('stands on a dashboard that nobody has arranged', function (): void {
    Livewire::test(CapellDashboard::class)->assertSeeLivewire(DefaultDashboardPanelWidget::class);
});

it('stays away from a person who may not see it', function (): void {
    DefaultDashboardPanelWidget::$allowed = false;

    Livewire::test(CapellDashboard::class)->assertDontSeeLivewire(DefaultDashboardPanelWidget::class);
});

it('leaves an arranged dashboard as it is', function (): void {
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences(test()->authenticatedUser(), true, [PersonalDraftsWidget::class], [], []);
    session()->put('capell.current_site_id', 0);

    Livewire::test(CapellDashboard::class)->assertDontSeeLivewire(DefaultDashboardPanelWidget::class);
});

it('can be taken off in Edit dashboard', function (): void {
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences(test()->authenticatedUser(), true, [PersonalDraftsWidget::class], [DefaultDashboardPanelWidget::class], []);
    session()->put('capell.current_site_id', 0);

    Livewire::test(CapellDashboard::class)->assertDontSeeLivewire(DefaultDashboardPanelWidget::class);
});
