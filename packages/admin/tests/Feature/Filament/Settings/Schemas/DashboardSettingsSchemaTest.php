<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Settings\Schemas;

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Settings\Schemas\DashboardSettingsSchema;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Feature\Filament\Settings\Schemas\Fixtures\FixtureDashboardContributor;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('admin', 'settings');

it('registers the dashboard settings schema under admin', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);

    expect($registry->hasGroup('admin'))->toBeTrue()
        ->and($registry->getSettingsClass('admin'))->toBe(AdminSettings::class)
        ->and($registry->getSchemas('admin'))->toHaveKey('DashboardSettingsSchema');
});

it('enables default audience overview stats when dashboard settings are opened, without storing them', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = ['list_pages' => true];
    $settings->save();

    DashboardSettingsSchema::make(Mockery::mock(Schema::class));

    // The form opens on the reconciled values; they are stored only when the form is saved.
    expect(AdminSettings::instance()->enabled_widgets)
        ->toHaveKey('capell_overview_visitors', true)
        ->toHaveKey('capell_overview_views_per_visitor', true)
        ->toHaveKey('capell_overview_pages', false)
        ->and(AdminSettings::instance()->refresh()->enabled_widgets)
        ->not->toHaveKey('capell_overview_visitors');
});

it('discovers contributor-declared widget toggles via allContributedKeys()', function (): void {
    app()->tag([FixtureDashboardContributor::class], DashboardSettingsContributor::TAG);

    $keys = DashboardSettingsSchema::allContributedKeys();

    expect(collect($keys)->pluck('key')->all())->toContain('fixture_a');
});

it('places a contributed widget in the section it declares, and in Content when it declares none or anything but a section case', function (): void {
    $contributor = new class implements DashboardSettingsContributor
    {
        public function settingsKeys(): array
        {
            return [
                ['key' => 'fixture_marketing', 'label' => 'Campaigns', 'group' => 'Fixture', 'section' => DashboardWidgetSectionEnum::Marketing],
                ['key' => 'fixture_plain', 'label' => 'Notes', 'group' => 'Fixture'],
            ];
        }
    };
    app()->instance('fixture.section_contributor', $contributor);
    app()->tag(['fixture.section_contributor'], DashboardSettingsContributor::TAG);

    $sections = collect(DashboardSettingsSchema::allContributedKeys())->pluck('section', 'key');

    expect($sections['fixture_marketing'])->toBe(DashboardWidgetSectionEnum::Marketing)
        ->and($sections['fixture_plain'])->toBe(DashboardWidgetSectionEnum::Content)
        ->and($sections['update_advisories'])->toBe(DashboardWidgetSectionEnum::Health)
        ->and($sections['capell_overview_visitors'])->toBe(DashboardWidgetSectionEnum::Marketing)
        // A string is not a section, even one that names a case.
        ->and(DashboardWidgetSectionEnum::resolve('marketing'))->toBe(DashboardWidgetSectionEnum::Content)
        ->and(DashboardWidgetSectionEnum::resolve('sales'))->toBe(DashboardWidgetSectionEnum::Content);
});

it('includes widget descriptions for the dashboard layout editor', function (): void {
    $keys = DashboardSettingsSchema::allContributedKeys();
    $myWorkQueue = collect($keys)->firstWhere('key', 'my_work_queue');
    $myWorkQueue = expectPresent($myWorkQueue);

    expect($myWorkQueue)->toBeArray()
        ->and($myWorkQueue['description'])->toBe(__('capell-admin::dashboard.widget_my_work_queue_description'));
});

it('keeps dashboard settings sections contained for readable field contrast', function (): void {
    $schema = Mockery::mock(Schema::class);
    $components = DashboardSettingsSchema::make($schema);

    $sections = collect($components)
        ->filter(fn (mixed $component): bool => $component instanceof Section);

    expect($sections)->not->toBeEmpty();

    $sections->each(function (Section $section): void {
        expect($section->isContained())->toBeTrue();
    });
});

it('shows the widget list first, with what each widget is for, and the item counts after it', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSeeHtmlInOrder([
            __('capell-admin::form.dashboard_widget_grid_helper'),
            __('capell-admin::dashboard.widget_my_work_queue_description'),
            __('capell-admin::form.dashboard_widget_settings_helper'),
        ]);
});

it('preserves explicitly saved visibility when opening dashboard settings', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = array_fill_keys(array_keys(AdminSettings::defaultWidgetOrder()), false);
    $settings->enabled_widgets = array_replace($settings->enabled_widgets, ['extensions.stats' => false]);
    $settings->save();

    $saved = $settings->enabled_widgets;

    DashboardSettingsSchema::make(Mockery::mock(Schema::class));

    expect(array_intersect_key(AdminSettings::instance()->refresh()->enabled_widgets, $saved))->toEqual($saved);
});
