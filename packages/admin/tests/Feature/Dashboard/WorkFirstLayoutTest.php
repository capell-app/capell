<?php

declare(strict_types=1);

use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Data\Dashboard\DashboardScopePreferenceData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\AttentionWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PublishingHealthWidget;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Fixtures\WorkFirstMetadataFixtureWidget;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Livewire\Livewire;
use Sinnbeck\DomAssertions\Support\DomParser;

uses(CreatesAdminUser::class);

it('saves an allowed personal order and rejects tampered widget keys', function (bool $allSites): void {
    test()->actingAsAdmin(['id' => 4007]);
    $site = Site::factory()->createOne(['id' => 1009]);
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardScope($user, new DashboardScopePreferenceData($allSites ? null : $site->id, null));
    // The site comes from the header site switcher.
    session()->put('capell.current_site_id', $allSites ? 0 : $site->id);
    $store->saveDashboardPreferences($user, $allSites, [PersonalDraftsWidget::class, PageViewsWidget::class], [], []);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')
        ->assertActionMounted('editWorkFirstLayout');
    $form = $component->get('mountedActions.0.data');
    $classes = array_column($form['widgets'], 'key');
    expect($form['selected_performance'])->toContain(PageViewsWidget::class);
    expect($classes)->not->toContain(DashboardAlertsFilamentWidget::class)
        ->not->toContain(DashboardKpisFilamentWidget::class);
    $order = array_reverse($classes);
    $form['widgets'] = array_map(static fn (string $key): array => ['key' => $key, 'size' => $key === PersonalDraftsWidget::class ? 'wide' : 'standard'], $order);
    $form['selected_performance'] = array_values(array_diff($form['selected_performance'], [PageViewsWidget::class]));
    $component->fillForm($form)->callMountedAction()
        ->assertRedirect(CapellDashboard::getUrl(parameters: ['filters' => $component->get('filters')]));
    $user->refresh();

    expect($store->dashboardLayout($user, $allSites))->toBe($order)
        ->and($store->dashboardLayout($user, ! $allSites))->toBeNull()
        ->and($store->dashboardOptions($user, $allSites)['hidden'])->toContain(PageViewsWidget::class)
        ->and($store->dashboardOptions($user, $allSites)['sizes'][PersonalDraftsWidget::class])->toBe('wide');
    $widget = new PersonalDraftsWidget;
    $widget->dashboardSize = 'wide';

    expect($widget->getColumnSpan())->toBe(['default' => 'full', 'lg' => 'full']);

    $tampered = $order;
    $tampered[0] = 'Not\\A\\Widget';
    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: [
        'widgets' => array_map(static fn (string $key): array => ['key' => $key], $tampered),
    ]);
    $user->refresh();
    expect($store->dashboardLayout($user, $allSites))->toBe($order);
})->with(['all sites' => true, 'one site' => false]);

it('renders translated and safely escaped widget names in the layout editor', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => [
        'label' => '<img src=x onerror=alert(1)>',
    ]]);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $component->assertActionMounted('editWorkFirstLayout');

    $html = $component->getMountedActionModalHtml();

    $xpath = new DOMXPath(DomParser::new($html)->getDocument());
    $repeaters = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-fo-repeater ")]');
    assert($repeaters instanceof DOMNodeList);
    expect($repeaters->length)->toBe(1);
    $repeater = $repeaters->item(0);
    assert($repeater instanceof DOMElement);
    $images = $xpath->query('.//img', $repeater);
    assert($images instanceof DOMNodeList);

    expect($repeater->textContent)->toContain((string) __('capell-admin::dashboard.work_first_drafts_heading'))
        ->toContain('<img src=x onerror=alert(1)>')
        ->and($images->length)->toBe(0);
});

it('does not save a changed layout when editing is cancelled', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $component->set('mountedActions.0.data.widgets', [
        ['key' => PersonalDraftsWidget::class, 'visible' => false, 'size' => 'wide'],
    ])->unmountAction();

    $store = resolve(AdminWorkspacePreferenceStore::class);
    expect($store->dashboardLayout($user, true))->toBeNull()
        ->and($store->dashboardOptions($user, true))->toBe(['hidden' => [], 'sizes' => []]);
});

it('keeps publishing blockers self-contained when attention is hidden', function (): void {
    $this->actingAsDeveloper();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $dashboard = new CapellDashboard;
    $visible = new ReflectionMethod($dashboard, 'isWorkFirstAttentionVisible');
    expect($visible->invoke($dashboard))->toBeTrue();

    $attention = AttentionWidget::class;
    $store->saveDashboardPreferences($user, true, [$attention], [$attention], []);
    expect($visible->invoke($dashboard))->toBeFalse();
    $store->saveDashboardPreferences($user, true, [$attention], [], []);
    expect($visible->invoke($dashboard))->toBeTrue();
    config()->set('capell-admin.dashboard.work_first.widgets', ['attention' => false]);
    expect($visible->invoke($dashboard))->toBeFalse();
});

it('restores defaults only when the editor is saved', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardPreferences($user, true, [PersonalDraftsWidget::class], [], [PersonalDraftsWidget::class => 'wide']);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $component->set('mountedActions.0.data.restore_defaults', true)->unmountAction();
    expect($store->dashboardLayout($user, true))->toBe([PersonalDraftsWidget::class]);

    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: ['restore_defaults' => true]);
    expect($store->dashboardLayout($user, true))->toBeNull()
        ->and($store->dashboardOptions($user, true))->toBe(['hidden' => [], 'sizes' => []]);
});

it('adds an optional content widget from its group and rejects cross-group tampering', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $form = new ReflectionMethod(CapellDashboard::class, 'layoutFormData')->invoke(new CapellDashboard);
    $form['selected_content'][] = ContentStatusWidget::class;
    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: $form);
    expect($store->dashboardOptions($user, true)['hidden'])->not->toContain(ContentStatusWidget::class);
    $saved = $store->dashboardLayout($user, true);

    $form['selected_performance'][] = PersonalDraftsWidget::class;
    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: $form);
    expect($store->dashboardLayout($user, true))->toBe($saved);
});

it('offers configured extension metadata safely in its group without adding it by default', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    $dashboard = new CapellDashboard;
    $group = new ReflectionMethod($dashboard, 'dashboardWidgetGroup');
    expect($group->invoke($dashboard, WorkFirstMetadataFixtureWidget::class))->toBe('extensions');

    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => [
        'group' => 'performance', 'label' => '<img src=x>', 'description' => '<script>alert(1)</script>', 'requirements' => '<b>Provider</b>',
    ]]);
    $dashboard = new CapellDashboard;
    $options = new ReflectionMethod($dashboard, 'groupWidgetOptions')->invoke($dashboard, 'performance');
    $html = $options[WorkFirstMetadataFixtureWidget::class];
    expect($html)->toContain('&lt;img src=x&gt;')->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('&lt;b&gt;Provider&lt;/b&gt;')->not->toContain('<script>')
        ->and($options[PageViewsWidget::class])->toContain('Preview')->toContain('visitor provider and mapping')
        ->and($options[DashboardTrafficChart::class])->toContain('Added');
    $form = new ReflectionMethod($dashboard, 'layoutFormData')->invoke($dashboard);
    expect($form['selected_performance'])->not->toContain(WorkFirstMetadataFixtureWidget::class)
        ->not->toContain(PageViewsWidget::class)
        ->toContain(DashboardTrafficChart::class);
});

it('applies class switches before visibility checks and preserves saved extension preferences', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardPreferences($user, true, [WorkFirstMetadataFixtureWidget::class], [], [WorkFirstMetadataFixtureWidget::class => 'wide']);

    config()->set('capell-admin.dashboard.work_first.widgets', [WorkFirstMetadataFixtureWidget::class => false]);
    WorkFirstMetadataFixtureWidget::$visibilityCalls = 0;
    $dashboard = new CapellDashboard;
    expect($dashboard->getWidgets())->not->toContain(WorkFirstMetadataFixtureWidget::class)
        ->and($dashboard->getWidgetsSchemaComponents([WorkFirstMetadataFixtureWidget::class]))->toBe([])
        ->and(WorkFirstMetadataFixtureWidget::$visibilityCalls)->toBe(0)
        ->and($store->dashboardLayout($user, true))->toBe([WorkFirstMetadataFixtureWidget::class])
        ->and($store->dashboardOptions($user, true)['sizes'][WorkFirstMetadataFixtureWidget::class])->toBe('wide');

    $form = new ReflectionMethod($dashboard, 'layoutFormData')->invoke($dashboard);
    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: $form);
    expect($store->dashboardLayout($user, true))->toContain(WorkFirstMetadataFixtureWidget::class)
        ->and($store->dashboardOptions($user, true)['sizes'][WorkFirstMetadataFixtureWidget::class])->toBe('wide');
    config()->set('capell-admin.dashboard.work_first.widgets', []);
    $restored = new CapellDashboard;
    $state = collect(new ReflectionMethod($restored, 'layoutFormState')->invoke($restored))->keyBy('key');
    expect($restored->getWidgets())->toContain(WorkFirstMetadataFixtureWidget::class)
        ->and($state->get(WorkFirstMetadataFixtureWidget::class)['visible'])->toBeTrue();
});

it('leaves publishing health out of a new dashboard but keeps it on offer in Edit dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $dashboard = new CapellDashboard;
    $ordered = new ReflectionMethod($dashboard, 'workFirstOrderedWidgets')->invoke($dashboard, $dashboard->getWidgets());
    $offered = new ReflectionMethod($dashboard, 'layoutWidgetKeys')->invoke($dashboard);

    expect($ordered)->not->toContain(PublishingHealthWidget::class)
        ->and($offered)->toContain(PublishingHealthWidget::class);
});

it('keeps Edit dashboard, the reports and package actions in one More actions menu instead of header buttons', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
        zone: AdminZone::DashboardMoreActions,
        key: 'tests.dashboard.more-action',
        resolver: static fn (): array => [Action::make('contributedTour')->label('Contributed tour')],
    ));

    $component = Livewire::test(CapellDashboard::class)
        ->assertActionVisible('editWorkFirstLayout')
        ->assertActionVisible('siteHealth')
        ->assertActionVisible('contributedTour')
        ->assertSee(__('capell-admin::list_kit.more_actions'));
    $header = array_values($component->instance()->getCachedHeaderActions());

    // New page is the one primary button; everything else is in the menu.
    expect($header)->toHaveCount(2)
        ->and($header[0]->getName())->toBe('create')
        ->and($header[1])->toBeInstanceOf(ActionGroup::class)
        ->and(array_keys($header[1]->getFlatActions()))->toContain('editWorkFirstLayout', 'siteHealth', 'contributedTour');
});

it('keeps a personal dashboard order saved before the More actions menu moved Edit dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $user = test()->authenticatedUser();
    // The default order puts Personal drafts before Page views; the saved order reverses them.
    $saved = [PageViewsWidget::class, PersonalDraftsWidget::class];
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($user, true, $saved, [], []);

    $component = Livewire::test(CapellDashboard::class);
    $dashboard = $component->instance();
    $classes = array_map(
        static fn (mixed $widget): string => is_string($widget) ? $widget : $widget->widget,
        new ReflectionMethod(CapellDashboard::class, 'workFirstOrderedWidgets')->invoke($dashboard, $dashboard->getWidgets()),
    );
    $editor = array_column($component->mountAction('editWorkFirstLayout')->get('mountedActions.0.data')['widgets'], 'key');

    expect(array_values(array_intersect($classes, $saved)))->toBe($saved)
        ->and(array_values(array_intersect($editor, $saved)))->toBe($saved);
});
