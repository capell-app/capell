<?php

declare(strict_types=1);

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\ContentSectionWidgetFirst;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\ContentSectionWidgetSecond;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\HealthSectionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\MarketingSectionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\PinnedSectionWidget;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-admin.dashboard.work_first.enabled', false);
    test()->actingAsAdmin(['id' => 4011]);
    Site::factory()->createOne(['id' => 1013]);
    app()->instance(DashboardFilamentWidgetRegistry::class, new DashboardFilamentWidgetRegistry);
    app()->forgetInstance(CapellAdminManager::class);
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
});

it('renders default-sort widgets in section order and saved order, after a pinned widget, even when the saved order interleaves sections', function (): void {
    foreach ([PinnedSectionWidget::class, MarketingSectionWidget::class, HealthSectionWidget::class, ContentSectionWidgetFirst::class, ContentSectionWidgetSecond::class] as $widget) {
        CapellAdmin::registerDashboardFilamentWidget($widget, DashboardEnum::Main);
    }

    // An order saved before sections existed: Marketing first, Health next, then the two Content widgets, the pinned one last.
    // All but the pinned widget keep Filament's default sort (-1), which no longer pins.
    $settings = AdminSettings::instance();
    $settings->widget_order = array_replace($settings->widget_order, [
        'widget_marketing_section' => 1,
        'widget_health_section' => 2,
        'widget_content_second' => 3,
        'widget_content_first' => 4,
        'widget_pinned_section' => 5,
    ]);
    $settings->save();

    Livewire::test(CapellDashboard::class)
        ->assertSuccessful()
        ->assertSeeInOrder([
            'wire:name="capell.admin.tests.feature.dashboard.fixtures.pinned-section-widget"',
            'wire:name="capell.admin.tests.feature.dashboard.fixtures.content-section-widget-second"',
            'wire:name="capell.admin.tests.feature.dashboard.fixtures.content-section-widget-first"',
            'wire:name="capell.admin.tests.feature.dashboard.fixtures.health-section-widget"',
            'wire:name="capell.admin.tests.feature.dashboard.fixtures.marketing-section-widget"',
        ], escape: false);
});
