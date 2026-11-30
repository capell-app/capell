<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Widgets\Dashboard\PageStatusFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

it('renders last-seven-day audience stats and hides the inventory counts by default', function (): void {
    Page::factory()->createOne();
    $this->actingAs($this->createUser());

    Livewire::test(PageStatusFilamentWidget::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.widget_capell_overview'))
        ->assertSee(__('capell-admin::dashboard.stat_visitors'))
        ->assertSee(__('capell-admin::dashboard.stat_views_per_visitor'))
        // The ratio is page views over the average of each day's distinct visitors.
        ->assertSee('Views per daily visitor')
        ->assertSee('Last 7 days')
        ->assertDontSee('Total pages')
        ->assertDontSee('Page types');
});

it('restores an inventory count when an operator switches it back on', function (): void {
    Page::factory()->createOne();

    $settings = AdminSettings::instance();
    $settings->enabled_widgets = ['capell_overview_pages' => true];
    $settings->save();

    $this->actingAs($this->createUser());

    Livewire::test(PageStatusFilamentWidget::class)
        ->assertOk()
        ->assertSee('Total pages')
        ->assertSee('1');
});

it('keeps unconfigured extension overview stats disabled by default', function (): void {
    CapellAdmin::registerOverviewStat(
        key: 'fixture_overview.optional',
        label: 'Optional fixture',
        value: 4,
        group: 'Fixture',
    );

    expect(CapellAdmin::getDefaultEnabledOverviewStatKeys())
        ->not->toContain('fixture_overview.optional')
        ->and(collect(CapellAdmin::getOverviewStats())->pluck('key'))
        ->not->toContain('fixture_overview.optional');
});

it('renders enabled extension overview stats', function (): void {
    CapellAdmin::registerOverviewStat(
        key: 'fixture_overview.articles',
        label: 'Articles',
        value: fn (): int => 12,
        group: 'Fixture',
        description: 'Published articles',
        sort: 5,
    );

    $settings = AdminSettings::instance();
    $settings->enabled_widgets = ['fixture_overview.articles' => true];
    $settings->save();

    $this->actingAs($this->createUser());

    Livewire::test(PageStatusFilamentWidget::class)
        ->assertOk()
        ->assertSee('Fixture')
        ->assertSee('Articles')
        ->assertSee('Published articles')
        ->assertSee('12');
});

it('hides disabled extension overview stats', function (): void {
    CapellAdmin::registerOverviewStat(
        key: 'fixture_overview.drafts',
        label: 'Drafts',
        value: fn (): int => 4,
        group: 'Fixture',
    );

    $settings = AdminSettings::instance();
    $settings->enabled_widgets = ['fixture_overview.drafts' => false];
    $settings->save();

    $this->actingAs($this->createUser());

    Livewire::test(PageStatusFilamentWidget::class)
        ->assertOk()
        ->assertDontSee('Drafts');
});
