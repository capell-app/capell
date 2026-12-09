<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\ResolveAdminLocaleForUserAction;
use Capell\Admin\Data\Settings\LanguageSetupData;
use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Components\Forms\DashboardFilamentWidgetSettings;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Settings\CoreSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('settings');

/** @return list<string> */
function settingsPageFormActionNames(SettingsPage $page): array
{
    $names = collect($page->getFormActions())
        ->map(fn (object $action): ?string => filamentObjectName($action))
        ->filter()
        ->values()
        ->all();

    return array_values($names);
}

/** @return list<string> */
function settingsPageHeaderActionNames(SettingsPage $page): array
{
    $getHeaderActions = new ReflectionMethod($page, 'getHeaderActions');
    $headerActions = $getHeaderActions->invoke($page);

    assert(is_array($headerActions));

    $names = collect($headerActions)
        ->map(fn (object $action): ?string => filamentObjectName($action))
        ->filter()
        ->values()
        ->all();

    return array_values($names);
}

it('refuses the settings page to a user without View:SettingsPage', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsUser();

    $this->get(SettingsPage::getUrl())->assertForbidden();
});

it('saves core settings via the settings page', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    expect(resolve(CoreSettings::class)->default_locale)->toBe('en');

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSchemaComponentStateSet('core.default_locale', 'en')
        ->assertSchemaComponentStateSet('core.allowed_image_sources', 'all')
        ->assertSchemaComponentStateSet('core.default_image_source', ImageSourceType::Media->value)
        ->fillForm([
            'core' => [
                'default_locale' => 'fr',
                'allowed_image_sources' => 'upload_media',
                'default_image_source' => ImageSourceType::Upload->value,
                'allowed_remote_image_domains' => ['cdn.example.com'],
                'allow_relative_image_urls' => false,
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(CoreSettings::class);

    $settings = resolve(CoreSettings::class);

    expect($settings->default_locale)->toBe('fr')
        ->and($settings->allowed_image_sources)->toBe('upload_media')
        ->and($settings->default_image_source)->toBe(ImageSourceType::Upload->value)
        ->and($settings->allowed_remote_image_domains)->toBe(['cdn.example.com'])
        ->and($settings->allow_relative_image_urls)->toBeFalse();

    expect(decodedSettingPayload('core', 'default_locale'))->toBe('fr')
        ->and(decodedSettingPayload('core', 'allowed_image_sources'))->toBe('upload_media');
});

it('uses form actions below the settings form by default', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->instance();

    expect(settingsPageFormActionNames($page))->toBe(['save'])
        ->and(settingsPageHeaderActionNames($page))->toBe([]);
});

it('moves settings form actions above the form when configured', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $settings = AdminSettings::instance();
    $settings->form_action_position = AdminFormActionPositionEnum::AboveForm;
    $settings->save();

    $page = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->instance();

    expect(settingsPageFormActionNames($page))->toBe([])
        ->and(settingsPageHeaderActionNames($page))->toBe(['save']);
});

it('saves html_editor setting via the settings page admin tab', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    expect(CapellAdmin::settings()->html_editor)->toBe(EditorEnum::RichEditor);

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSchemaComponentStateSet('admin.html_editor', EditorEnum::RichEditor)
        ->fillForm([
            'admin' => ['html_editor' => EditorEnum::TinyMCE->value],
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDispatched('refresh-sidebar');

    expect(CapellAdmin::settings()->html_editor)->toBe(EditorEnum::TinyMCE);

    expect(decodedSettingPayload('admin', 'html_editor'))->toBe(EditorEnum::TinyMCE->value);
});

it('saves form action position setting via the settings page admin tab', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    expect(CapellAdmin::settings()->form_action_position)->toBe(AdminFormActionPositionEnum::BelowForm);

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSchemaComponentStateSet('admin.form_action_position', AdminFormActionPositionEnum::BelowForm)
        ->fillForm([
            'admin' => ['form_action_position' => AdminFormActionPositionEnum::AboveForm->value],
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDispatched('refresh-sidebar');

    expect(CapellAdmin::settings()->form_action_position)->toBe(AdminFormActionPositionEnum::AboveForm);

    expect(decodedSettingPayload('admin', 'form_action_position'))->toBe(AdminFormActionPositionEnum::AboveForm->value);
});

it('persists missing default admin settings before saving the settings page admin tab', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    DB::table('settings')
        ->where('group', 'admin')
        ->where('name', 'widget_order')
        ->delete();

    app()->forgetInstance(AdminSettings::class);

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->fillForm([
            'admin' => ['html_editor' => EditorEnum::TinyMCE->value],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    assertDatabaseHas('settings', [
        'group' => 'admin',
        'name' => 'widget_order',
    ]);

    expect(decodedSettingPayload('admin', 'html_editor'))->toBe(EditorEnum::TinyMCE->value);
});

it('persists dashboard Filament widget layout across settings page admin tab saves', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $settings = AdminSettings::instance();
    $settings->widget_order = [
        'site_stats_overview' => 1,
        'my_work_queue' => 2,
        'recently_published' => 3,
    ];
    $settings->save();

    $component = Livewire::test(SettingsPage::class)->assertSuccessful();

    // The form lists every dashboard widget by section; drag My work queue to the top of Content and turn Site stats off.
    $layout = array_map(array_values(...), $component->get('data.admin.widget_layout'));
    expect(array_column($layout['content'], 'key'))->toContain('my_work_queue', 'recently_published')
        ->and(array_column($layout['marketing'], 'key'))->toContain('site_stats_overview');

    $content = $layout['content'];
    $moved = array_values(array_filter($content, fn (array $item): bool => $item['key'] === 'my_work_queue'));
    $layout['content'] = [...$moved, ...array_values(array_filter($content, fn (array $item): bool => $item['key'] !== 'my_work_queue'))];
    $layout = array_map(fn (array $items): array => array_map(fn (array $item): array => [...$item, 'enabled' => $item['key'] !== 'site_stats_overview'], $items), $layout);

    $component
        ->fillForm(['admin' => ['widget_layout' => $layout]])
        ->call('save')
        ->assertHasNoFormErrors();

    $freshSettings = AdminSettings::instance()->refresh();
    $expectedOrder = [];

    foreach (array_column([...$layout['content'], ...$layout['health'], ...$layout['marketing']], 'key') as $index => $key) {
        $expectedOrder[$key] = $index + 1;
    }

    expect($freshSettings->widget_order)->toMatchArray($expectedOrder)
        ->and($freshSettings->widget_order['my_work_queue'])->toBe(1)
        ->and($freshSettings->enabled_widgets)->toMatchArray([
            'my_work_queue' => true,
            'site_stats_overview' => false,
        ]);
});

it('shows each report description as visible text under its name in report visibility', function (): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $description = e(__('capell-admin::reports.public_render_safety_description'));

    // A tooltip would carry the text only inside an attribute; a visible line is a text node.
    expect(Livewire::test(SettingsPage::class)->assertSuccessful()->html())
        ->toMatch('/>\s*' . preg_quote($description, '/') . '\s*</');
});

it('rejects an image default excluded by the selected policy', function (string $policy, string $source): void {
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    Livewire::test(SettingsPage::class)
        ->fillForm(['core' => ['allowed_image_sources' => $policy, 'default_image_source' => $source]])
        ->call('save')
        ->assertHasFormErrors(['core.default_image_source']);

    expect(resolve(CoreSettings::class)->refresh()->allowed_image_sources)->toBe('all');
})->with([
    ['upload_only', ImageSourceType::Media->value],
    ['url_media', ImageSourceType::Upload->value],
]);

it('shows effective language controls without changing locale precedence', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    config()->set('app.locale', 'en_GB');
    $settings = resolve(CoreSettings::class);
    $settings->default_locale = 'fr';
    $settings->save();

    Livewire::test(SettingsPage::class)
        ->assertSee('data-capell-language-setup', false)
        ->assertSee(__('capell-admin::generic.settings_core_language_info'))
        ->assertSee(__('capell-admin::form.language_learn_more'))
        ->assertSee(LanguageSetupData::DOCS_URL, false)
        ->assertSchemaComponentStateSet('core.default_locale', 'fr');

    expect(ResolveAdminLocaleForUserAction::run(test()->authenticatedUser()))->toBe('en_GB');
});

it('persists deliberate dashboard layouts through save and revisit', function (bool $enabled): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = array_replace($settings->enabled_widgets, ['extensions.stats' => ! $enabled]);
    $settings->save();

    $page = Livewire::test(SettingsPage::class);
    $layout = array_map(
        fn (array $items): array => array_map(fn (array $widget): array => [...$widget, 'enabled' => $enabled], $items),
        $page->get('data.admin.widget_layout'),
    );

    $page->fillForm(['admin' => ['widget_layout' => $layout]])->call('save')->assertHasNoFormErrors();
    Livewire::test(SettingsPage::class)->assertSuccessful();
    $saved = AdminSettings::instance()->refresh()->enabled_widgets;
    foreach (array_merge(...array_values(array_map(array_values(...), $layout))) as $widget) {
        expect($saved[$widget['key']])->toBe($enabled);
    }

    expect($saved['extensions.stats'])->toBe(! $enabled);
})->with([true, false]);

it('reviews the explicit main dashboard reset before saving only that scope', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = array_fill_keys(array_keys(AdminSettings::defaultWidgetOrder()), false);
    $settings->save();

    $saved = $settings->enabled_widgets;
    $page = Livewire::test(SettingsPage::class);
    $section = collect($page->instance()->form->getFlatComponents(withHidden: true))->first(
        fn ($component): bool => $component instanceof Section && array_any(
            $component->getHeaderActions(),
            fn (Action|ActionGroup $action): bool => $action instanceof Action && $action->getName() === 'restoreMainDashboardLayout',
        ),
    );
    throw_unless($section instanceof Section, RuntimeException::class);
    $key = $section->getKey();
    throw_unless(is_string($key), RuntimeException::class);
    $page->callAction(TestAction::make('restoreMainDashboardLayout')->schemaComponent(str($key)->after('form.')->toString(), schema: 'form'));
    expect(AdminSettings::instance()->refresh()->enabled_widgets['list_pages'])->toBeFalse();
    $layout = collect($page->get('data.admin.widget_layout'))->flatten(1);
    expect($layout->firstWhere('key', 'list_pages')['enabled'])->toBeTrue();
    $page->call('save')->assertHasNoFormErrors();
    expect(AdminSettings::instance()->refresh()->enabled_widgets['list_pages'])->toBeTrue()
        ->and(AdminSettings::instance()->refresh()->enabled_widgets['extensions.stats'])->toBe($saved['extensions.stats']);
});

it('shows every admin setting description as visible text, even with helper tooltips turned off', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    $settings = AdminSettings::instance();
    $settings->show_helper_tooltips = false;
    $settings->save();

    Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.html_editor_helper'))
        ->assertSee(__('capell-admin::form.sidebar_collapsible_helper'))
        ->assertSee(__('capell-admin::form.hide_info_banner_helper'))
        ->assertSee(__('capell-admin::form.enable_support_actions_user_bridge_helper'));
});

it('saves the dashboard widget order from the dragged position, not a typed number', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.dashboard_widget_grid_helper'));

    $dragged = array_reverse($page->get('data.admin.widget_layout.content'), true);
    $keys = array_column(array_values($dragged), 'key');

    $page->set('data.admin.widget_layout.content', $dragged)
        ->call('save')
        ->assertHasNoFormErrors();

    $order = AdminSettings::instance()->refresh()->widget_order;

    expect($order[$keys[0]])->toBe(1)
        ->and($order[$keys[1]])->toBe(2)
        ->and($order[$keys[count($keys) - 1]])->toBe(count($keys));
});

it('does not repeat a placeholder under dashboard widgets that have no description', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)->assertSuccessful();
    $withoutDescription = collect($page->get('data.admin.widget_layout.content'))
        ->filter(fn (array $widget): bool => blank($widget['description'] ?? null));

    expect($withoutDescription)->not->toBeEmpty();

    $page->assertDontSee('No description provided for this widget.');
});

it('groups dashboard widgets under Content, Health and Marketing tabs', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSeeInOrder([
            __('capell-admin::dashboard.section_content'),
            __('capell-admin::dashboard.section_health'),
            __('capell-admin::dashboard.section_marketing'),
        ]);

    expect(array_column($page->get('data.admin.widget_layout.content'), 'key'))->toContain('my_work_queue', 'list_pages')
        ->and(array_column($page->get('data.admin.widget_layout.health'), 'key'))->toContain('update_advisories')
        ->and(array_column($page->get('data.admin.widget_layout.marketing'), 'key'))->toContain('site_stats_overview');
});

it('saves the dashboard order as Content, then Health, then Marketing', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)->assertSuccessful();
    $layout = array_map(array_values(...), $page->get('data.admin.widget_layout'));

    $page->call('save')->assertHasNoFormErrors();

    $order = AdminSettings::instance()->refresh()->widget_order;
    $sectionOf = [];

    // Pinned widgets keep their own place, so only the three section lists are ordered.
    foreach (['content', 'health', 'marketing'] as $section) {
        foreach ($layout[$section] as $item) {
            $sectionOf[$item['key']] = $section;
        }
    }

    $savedSequence = collect($order)->only(array_keys($sectionOf))->sort()->keys()->map(fn (string $key): string => $sectionOf[$key])->values()->all();

    expect($savedSequence)->toBe([
        ...array_fill(0, count($layout['content']), 'content'),
        ...array_fill(0, count($layout['health']), 'health'),
        ...array_fill(0, count($layout['marketing']), 'marketing'),
    ]);
});

it('shows dashboard widgets in section order, keeping the order dragged within each section', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(SettingsPage::class)->assertSuccessful();
    $dragged = array_reverse(array_values($page->get('data.admin.widget_layout.content')));
    $page->set('data.admin.widget_layout.content', $dragged)->call('save')->assertHasNoFormErrors();

    $layout = array_map(array_values(...), Livewire::test(SettingsPage::class)->get('data.admin.widget_layout'));
    $sectionOf = [];

    foreach (['content', 'health', 'marketing'] as $section) {
        foreach ($layout[$section] as $item) {
            $sectionOf[$item['key']] = $section;
        }
    }

    // Widgets with a negative Filament sort pin themselves to the top of the dashboard whatever the saved order.
    $shown = collect(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main))
        ->filter(fn (string $widgetClass): bool => method_exists($widgetClass, 'settingsKey') && ($widgetClass::getSort() ?? 0) >= 0)
        ->map(fn (string $widgetClass): string => $widgetClass::settingsKey())
        ->filter(fn (string $key): bool => isset($sectionOf[$key]))
        ->values();
    $rank = ['content' => 0, 'health' => 1, 'marketing' => 2];
    $shownSections = $shown->map(fn (string $key): string => $sectionOf[$key])->all();
    $shownContent = $shown->filter(fn (string $key): bool => $sectionOf[$key] === 'content')->values()->all();

    expect($shownContent)->toHaveCount(2)
        ->and($shownSections)->toContain('marketing')
        ->and(array_column($layout['content'], 'key'))->toBe(array_column($dragged, 'key'))
        ->and($shownSections)->toBe(collect($shownSections)->sortBy(fn (string $section): int => $rank[$section])->values()->all())
        ->and($shownContent)->toBe(array_values(array_intersect(array_column($dragged, 'key'), $shownContent)));
});

it('keeps the relative order of a saved order that interleaves sections, within each section', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    $settings = AdminSettings::instance();
    $settings->widget_order = array_replace($settings->widget_order, [
        'recent_activity' => 1,
        'site_stats_overview' => 2,
        'update_advisories' => 3,
        'list_pages' => 4,
    ]);
    $settings->save();

    $page = Livewire::test(SettingsPage::class)->assertSuccessful();
    $content = array_column(array_values($page->get('data.admin.widget_layout.content')), 'key');

    expect(array_values(array_intersect($content, ['recent_activity', 'list_pages'])))->toBe(['recent_activity', 'list_pages']);

    $page->call('save')->assertHasNoFormErrors();
    $order = AdminSettings::instance()->refresh()->widget_order;

    expect($order['recent_activity'])->toBeLessThan($order['list_pages'])
        ->and($order['list_pages'])->toBeLessThan($order['update_advisories'])
        ->and($order['update_advisories'])->toBeLessThan($order['site_stats_overview']);
});

it('lists pinned dashboard widgets as fixed at the top, not draggable, and keeps their place when saved', function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    $settings = AdminSettings::instance();
    $settings->widget_order = array_replace($settings->widget_order, ['account' => 7]);
    $settings->save();

    $page = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.dashboard_widgets_pinned'));
    $layout = array_map(array_values(...), $page->get('data.admin.widget_layout'));
    $pinnedList = collect($page->instance()->form->getFlatComponents(withHidden: true))
        ->first(fn (mixed $component): bool => $component instanceof DashboardFilamentWidgetSettings && $component->getName() === 'pinned');

    expect(array_column($layout['pinned'], 'key'))->toContain('account', 'analytics_overview')
        ->and(array_column([...$layout['content'], ...$layout['health'], ...$layout['marketing']], 'key'))->not->toContain('account')
        ->and($pinnedList)->toBeInstanceOf(DashboardFilamentWidgetSettings::class)
        ->and($pinnedList?->isReorderable())->toBeFalse();

    $layout['pinned'] = array_map(fn (array $item): array => [...$item, 'enabled' => $item['key'] !== 'account'], $layout['pinned']);
    $page->fillForm(['admin' => ['widget_layout' => $layout]])->call('save')->assertHasNoFormErrors();

    $saved = AdminSettings::instance()->refresh();

    expect($saved->enabled_widgets['account'])->toBeFalse()
        ->and($saved->widget_order)->toHaveKey('account', 7);
});
