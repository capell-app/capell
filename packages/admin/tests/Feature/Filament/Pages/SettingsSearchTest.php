<?php

declare(strict_types=1);

use Capell\Admin\Actions\Agent\UpdateAgentSettingsAction;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Settings\AdvancedSettingsSection;
use Capell\Admin\Settings\AdminSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('settings');

beforeEach(function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
});

it('finds a setting by its label and links to the tab it is on', function (): void {
    $search = Livewire::test(SettingsPage::class)
        ->set('settingsSearch', mb_strtolower((string) __('capell-admin::form.allowed_image_sources')))
        ->assertSuccessful()
        ->assertSeeHtml('data-settings-search-result="core.allowed_image_sources"');

    $result = collect($search->instance()->settingsSearchResults())->firstWhere('key', 'core.allowed_image_sources');

    expect(str_starts_with((string) $result->url, SettingsPage::getUrl(['tab' => 'core']) . '#'))->toBeTrue()
        ->and($result->advanced)->toBeFalse();
});

it('finds a setting by words from its help text and says it sits under Advanced', function (): void {
    $search = Livewire::test(SettingsPage::class)
        ->set('settingsSearch', 'local paths')
        ->assertSeeHtml('data-settings-search-result="core.allow_relative_image_urls"')
        ->assertDontSeeHtml('data-settings-search-result="core.allowed_image_sources"');

    $result = collect($search->instance()->settingsSearchResults())->firstWhere('key', 'core.allow_relative_image_urls');

    expect($result->advanced)->toBeTrue();
});

it('says so when no setting matches, and shows no results before anything is typed', function (): void {
    Livewire::test(SettingsPage::class)
        ->assertDontSeeHtml('data-settings-search-result=')
        ->assertDontSeeHtml('data-settings-search-empty')
        ->set('settingsSearch', 'zzqx no such setting')
        ->assertSeeHtml('data-settings-search-empty')
        ->assertDontSeeHtml('data-settings-search-result=');
});

it('keeps rarely changed settings in a collapsed Advanced section at the end of their tab', function (): void {
    $form = Livewire::test(SettingsPage::class)->instance()->form;

    $advanced = collect($form->getFlatComponents(withHidden: true))
        ->filter(fn (mixed $component): bool => $component instanceof Section && AdvancedSettingsSection::isAdvanced($component));

    expect($advanced)->not->toBeEmpty()
        ->and($advanced->every(fn (Section $section): bool => $section->isCollapsed()))->toBeTrue();

    $fields = $advanced
        ->flatMap(fn (Section $section): array => array_values($section->getChildSchema()?->getFlatFields(withHidden: true) ?? []))
        ->map(fn (Field $field): string => (string) $field->getStatePath(isAbsolute: false))
        ->all();

    expect($fields)->toEqualCanonicalizing([
        'allowed_remote_image_domains',
        'allow_relative_image_urls',
        'sidebar_collapsible',
        'form_action_position',
        'show_configurator_path_hints',
        'enable_import_export',
        'show_resource_statistics',
        'show_list_charts',
        'show_page_list_urls',
        'enable_header_navigation_tree',
    ]);
});

dataset('deleted admin settings', [
    'hide_info_banner',
    'enable_activity_timeline',
    'enable_login_audit_user_bridge',
    'enable_publishing_studio_user_bridge',
    'enable_agent_bridge_user_bridge',
    'enable_security_access_user_bridge',
    'enable_content_ownership_user_bridge',
    'enable_support_actions_user_bridge',
]);

it('no longer offers an admin setting with only one sensible value', function (string $setting): void {
    expect(AdminSettings::instance()->toArray())->not->toHaveKey($setting);

    Livewire::test(SettingsPage::class)
        ->assertFormFieldDoesNotExist('admin.' . $setting);

    // An agent that sends it is refused, as for any other name that is not a setting.
    expect(fn (): array => (new UpdateAgentSettingsAction)->handle('admin', [$setting => true]))
        ->toThrow(ValidationException::class, __('capell-admin::agent.settings_keys_invalid'));
})->with('deleted admin settings');

it('removes the stored values of deleted settings when upgrading', function (): void {
    $stored = [
        ['group' => 'admin', 'name' => 'hide_info_banner'],
        ['group' => 'admin', 'name' => 'enable_support_actions_user_bridge'],
        ['group' => 'frontend', 'name' => 'custom_error_page_enabled'],
        ['group' => 'frontend', 'name' => 'enable_static_generation'],
    ];

    foreach ($stored as $row) {
        DB::table('settings')->updateOrInsert($row, ['locked' => false, 'payload' => json_encode(false)]);
    }

    (require dirname(__DIR__, 4) . '/database/settings/2026_12_10_000001_01_delete_single_value_admin_settings.php')->up();
    (require dirname(__DIR__, 6) . '/packages/frontend/database/settings/2026_12_10_000001_delete_single_value_frontend_settings.php')->up();

    foreach ($stored as $row) {
        expect(DB::table('settings')->where($row)->exists())->toBeFalse();
    }

    // The settings that stay still load.
    expect(AdminSettings::instance()->show_helper_tooltips)->toBeBool();
});
