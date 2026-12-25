<?php

declare(strict_types=1);

use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Settings\AdminSettingsSchema;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('admin', 'settings');

it('registers admin settings schema in registry', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);

    expect($registry->hasGroup('admin'))->toBeTrue()
        ->and($registry->getSettingsClass('admin'))->toBe(AdminSettings::class)
        ->and($registry->getSchemas('admin'))->toHaveKey('AdminSettingsSchema');
});

it('admin settings schema implements hasschema contract', function (): void {
    $interfaces = class_implements(AdminSettingsSchema::class);

    expect($interfaces)->toContain(HasSchema::class);
});

it('admin settings schema returns form components', function (): void {
    $schema = Mockery::mock(Schema::class);
    $components = AdminSettingsSchema::make($schema);

    expect($components)->toBeArray();
});

it('admin settings fields are grouped inside contained sections', function (): void {
    $schema = Mockery::mock(Schema::class);
    $components = AdminSettingsSchema::make($schema);

    expect($components)
        ->toHaveCount(3)
        ->each->toBeInstanceOf(Section::class);

    foreach ($components as $component) {
        expect($component->isContained())->toBeTrue();
    }

    expect(array_map(function (Section $section): string {
        $description = $section->getDescription();

        return $description instanceof Htmlable ? $description->toHtml() : (string) $description;
    }, $components))
        ->toBe([
            __('capell-admin::generic.admin_settings_description'),
            __('capell-admin::form.header_items_description'),
            __('capell-admin::form.settings_advanced_description'),
        ]);
});

it('admin settings schema exposes form action position control', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertFormFieldExists('admin.form_action_position');
});

it('persists the hidden-until-opened sidebar setting', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->sidebar_collapsible = SidebarCollapseEnum::HiddenUntilOpened;
    $settings->save();

    app()->forgetInstance(AdminSettings::class);

    expect(resolve(AdminSettings::class)->sidebar_collapsible)->toBe(SidebarCollapseEnum::HiddenUntilOpened);
});

it('admin settings schema exposes header navigation tree control', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertFormFieldExists('admin.enable_header_navigation_tree');
});

it('admin settings schema form action position control has translated labels and helper text', function (): void {
    $translationKeys = [
        'form_action_position',
        'form_action_position_helper',
        'admin_form_action_position_above_form',
        'admin_form_action_position_below_form',
    ];

    foreach ($translationKeys as $translationKey) {
        expect(__('capell-admin::form.' . $translationKey))->not->toBe('capell-admin::form.' . $translationKey);
    }
});

it('admin settings schema has a translated hidden-until-opened sidebar option', function (): void {
    expect(SidebarCollapseEnum::HiddenUntilOpened->getLabel())->toBe(__('capell-admin::generic.hidden_until_opened'))
        ->and(__('capell-admin::form.sidebar_collapsible_helper'))->not->toBe('capell-admin::form.sidebar_collapsible_helper');
});

it('starts with the update check off and says what is asked when it is on', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->assertSchemaStateSet(['admin.check_for_updates' => false])
        ->assertFormFieldEnabled('admin.check_for_updates')
        ->assertSee(__('capell-admin::form.check_for_updates_helper'))
        ->fillForm(['admin.check_for_updates' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(resolve(AdminSettings::class)->refresh()->check_for_updates)->toBeTrue();
});

it('shows what the server configuration decides about the update check, and leaves the stored choice alone', function (bool $configured): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    AdminSettings::instance()->fill(['check_for_updates' => ! $configured])->save();
    config(['capell-admin.upgrades.api_enabled' => $configured]);

    Livewire::test(SettingsPage::class)
        ->assertSchemaStateSet(['admin.check_for_updates' => $configured])
        ->assertFormFieldDisabled('admin.check_for_updates')
        ->assertSee(__('capell-admin::form.check_for_updates_configured'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(resolve(AdminSettings::class)->refresh()->check_for_updates)->toBe(! $configured);
})->with(['on' => [true], 'off' => [false]]);

it('admin settings schema exposes the page list URL control with translated text', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertFormFieldExists('admin.show_page_list_urls');

    foreach (['show_page_list_urls', 'show_page_list_urls_helper'] as $translationKey) {
        expect(__('capell-admin::form.' . $translationKey))->not->toBe('capell-admin::form.' . $translationKey);
    }
});

it('admin settings schema header navigation tree control has translated labels and helper text', function (): void {
    foreach (['enable_header_navigation_tree', 'enable_header_navigation_tree_helper'] as $translationKey) {
        expect(__('capell-admin::form.' . $translationKey))->not->toBe('capell-admin::form.' . $translationKey);
    }
});
