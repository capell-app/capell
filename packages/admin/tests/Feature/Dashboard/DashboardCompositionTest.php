<?php

declare(strict_types=1);

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\CompositionDashboard;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\VisibleCompositionWidget;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\ActionGroup;
use Filament\Widgets\AccountWidget;

uses(CreatesAdminUser::class);

it('keeps additional contributions in the specialist tools view', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    CapellAdmin::registerDashboardFilamentWidget(VisibleCompositionWidget::class, DashboardEnum::Main);
    CapellAdmin::registerDashboardFilamentWidget(AccountWidget::class, DashboardEnum::Main);

    expect((new DashboardToolsPage)->getWidgets())->toContain(VisibleCompositionWidget::class)->not->toContain(AccountWidget::class);
});

it('respects role report visibility in the dashboard reports menu', function (): void {
    $actor = test()->createUserWithRole('super_admin');
    test()->actingAs($actor);
    $settings = AdminSettings::instance();
    $roleNames = $actor->getRoleNames();
    $reportVisibility = $settings->enabled_reports_by_role;
    foreach ($roleNames as $roleName) {
        $reportVisibility[$roleName]['core.public_render_safety'] = false;
    }

    $settings->enabled_reports_by_role = $reportVisibility;
    $settings->save();

    $actions = (new CompositionDashboard)->headerActionsForTest();
    $groups = array_values(array_filter($actions, fn (mixed $action): bool => $action instanceof ActionGroup));

    expect($groups)->toHaveCount(1)
        ->and(array_keys($groups[0]->getFlatActions()))->toContain('siteHealth')
        ->not->toContain('report_core.public_render_safety');
});
