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
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\AttentionWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PopularPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PublishingHealthWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RecentlyUpdatedWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\UrgentSummaryWidget;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Fixtures\WorkFirstMetadataFixtureWidget;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Livewire\Livewire;
use Sinnbeck\DomAssertions\Support\DomParser;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class);

/** @return array<string, string> the name Edit dashboard lists each widget under */
function workFirstEditorWidgetNames(string $html): array
{
    $page = domXPath($html);
    $names = [];

    foreach (domElements($page, '//input[@type="checkbox"][@value]') as $box) {
        $name = domElement($page, 'ancestor::label[1]//span[contains(@class, "fi-fo-checkbox-list-option-label")]', $box);
        $names[domAttribute($box, 'value')] = trim(domText($name));
    }

    return $names;
}

/** The number of tick boxes Edit dashboard has for a widget in one of its groups. */
function workFirstEditorBoxesInGroup(string $html, string $widget, string $group): int
{
    return domCount(domXPath($html), '//input[@type="checkbox"][@value="' . $widget . '"][@*[contains(., "selected_' . $group . '")]]');
}

/** Whether the publishing card is told that the Attention card is on the page too. */
function workFirstPublishingSeesAttention(): bool
{
    $card = new CapellDashboard()->getWidgetsSchemaComponents([PublishingHealthWidget::class])[0];
    assert($card instanceof LivewireComponent);

    return $card->getData()['attentionVisible'];
}

it('saves an allowed personal order and rejects tampered widget keys', function (bool $allSites): void {
    test()->actingAsAdmin(['id' => 4007]);
    $site = Site::factory()->createOne(['id' => 1009]);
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
    $order = array_values(array_diff(array_reverse($classes), [PageViewsWidget::class]));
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
    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => [
        'label' => '<img src=x onerror=alert(1)>',
    ]]);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $component->assertActionMounted('editWorkFirstLayout');

    $html = $component->getMountedActionModalHtml();

    $xpath = new DOMXPath(DomParser::new($html)->getDocument());
    $options = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-fo-checkbox-list ")]');
    assert($options instanceof DOMNodeList);
    $images = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-fo-checkbox-list ")]//img');
    assert($images instanceof DOMNodeList);
    $text = '';
    foreach ($options as $node) {
        $text .= ' ' . $node->textContent;
    }

    expect($text)->toContain((string) __('capell-admin::dashboard.work_first_drafts_heading'))
        ->toContain('<img src=x onerror=alert(1)>')
        ->and($images->length)->toBe(0);
});

it('does not save a changed layout when editing is cancelled', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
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
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    // Attention is not in any role's starting widgets.
    expect(workFirstPublishingSeesAttention())->toBeFalse();

    $attention = AttentionWidget::class;
    $store->saveDashboardPreferences($user, true, [$attention], [$attention], []);
    expect(workFirstPublishingSeesAttention())->toBeFalse();
    $store->saveDashboardPreferences($user, true, [$attention], [], []);
    expect(workFirstPublishingSeesAttention())->toBeTrue();
    config()->set('capell-admin.dashboard.work_first.widgets', ['attention' => false]);
    expect(workFirstPublishingSeesAttention())->toBeFalse();
});

it('resets the dashboard only when Reset to default is confirmed', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardPreferences($user, true, [PersonalDraftsWidget::class], [], [PersonalDraftsWidget::class => 'wide']);

    Livewire::test(CapellDashboard::class)->mountAction([TestAction::make('editWorkFirstLayout'), TestAction::make('resetDashboard')])->unmountAction();
    expect($store->dashboardLayout($user, true))->toBe([PersonalDraftsWidget::class]);

    Livewire::test(CapellDashboard::class)->callAction([TestAction::make('editWorkFirstLayout'), TestAction::make('resetDashboard')]);
    expect($store->dashboardLayout($user, true))->toBeNull()
        ->and($store->dashboardOptions($user, true))->toBe(['hidden' => [], 'sizes' => []]);
});

it('adds an optional content widget from its group and rejects cross-group tampering', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $content = $component->get('mountedActions.0.data.selected_content');
    $component->set('mountedActions.0.data.selected_content', [...$content, RecentlyUpdatedWidget::class])
        ->callMountedAction()->assertHasNoActionErrors();
    $saved = $store->dashboardLayout($user, true);
    expect($store->dashboardOptions($user, true)['hidden'])->not->toContain(RecentlyUpdatedWidget::class)
        ->and($saved)->toContain(RecentlyUpdatedWidget::class);

    // A widget ticked under a group it does not belong to is refused and nothing changes.
    $tampered = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $tampered->set('mountedActions.0.data.selected_performance', [PersonalDraftsWidget::class])->callMountedAction();
    expect($store->dashboardLayout($user, true))->toBe($saved);
});

it('offers configured extension metadata safely in its group without adding it by default', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    $html = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml();
    expect(workFirstEditorBoxesInGroup($html, WorkFirstMetadataFixtureWidget::class, 'extensions'))->toBe(1);

    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => [
        'group' => 'performance', 'label' => '<img src=x>', 'description' => '<script>alert(1)</script>', 'requirements' => '<b>Provider</b>',
    ]]);
    $editor = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $html = $editor->getMountedActionModalHtml();
    expect($html)->toContain('&lt;img src=x&gt;')->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)')
        ->and(workFirstEditorBoxesInGroup($html, WorkFirstMetadataFixtureWidget::class, 'performance'))->toBe(1);
    expect($editor->get('mountedActions.0.data.selected_performance'))->not->toContain(WorkFirstMetadataFixtureWidget::class)
        ->not->toContain(PageViewsWidget::class)
        ->not->toContain(DashboardTrafficChart::class);
});

it('applies class switches before visibility checks and preserves saved extension preferences', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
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

    // Saving the editor as it opened keeps the choice for a widget that is switched off.
    Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')
        ->callMountedAction()->assertHasNoActionErrors()->assertRedirect();
    $user->refresh();
    expect($store->dashboardLayout($user, true))->toContain(WorkFirstMetadataFixtureWidget::class)
        ->and($store->dashboardOptions($user, true)['sizes'][WorkFirstMetadataFixtureWidget::class])->toBe('wide');
    config()->set('capell-admin.dashboard.work_first.widgets', []);
    $restored = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    expect((new CapellDashboard)->getWidgets())->toContain(WorkFirstMetadataFixtureWidget::class)
        ->and($restored->get('mountedActions.0.data.selected_extensions'))->toContain(WorkFirstMetadataFixtureWidget::class);
});

it('leaves publishing health out of a new dashboard but keeps it on offer in Edit dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $editor = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $shown = array_column($editor->get('mountedActions.0.data.widgets'), 'key');

    expect($shown)->toContain(PersonalDraftsWidget::class)
        ->not->toContain(PublishingHealthWidget::class)
        ->and(workFirstEditorWidgetNames($editor->getMountedActionModalHtml()))->toHaveKey(PublishingHealthWidget::class);
});

it('keeps Edit dashboard, the reports and package actions in one More actions menu instead of header buttons', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();
    resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
        zone: AdminZone::DashboardMoreActions,
        key: 'tests.dashboard.more-action',
        resolver: static fn (): array => [Action::make('contributedTour')->label('Contributed tour')],
    ));

    $component = Livewire::test(CapellDashboard::class)
        ->assertActionVisible('addDashboardWidget')
        ->assertActionVisible('editWorkFirstLayout')
        ->assertActionVisible('siteHealth')
        ->assertActionVisible('contributedTour')
        ->assertSee(__('capell-admin::list_kit.more_actions'));
    $header = array_values($component->instance()->getCachedHeaderActions());

    // New page is the one primary button; everything else is in the menu.
    expect($header)->toHaveCount(2)
        ->and($header[0]->getName())->toBe('create')
        ->and($header[1])->toBeInstanceOf(ActionGroup::class)
        ->and(array_keys($header[1]->getFlatActions()))->toContain('addDashboardWidget', 'editWorkFirstLayout', 'siteHealth', 'contributedTour');
});

it('keeps a personal dashboard order saved before the More actions menu moved Edit dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    // The default order puts Personal drafts before Page views; the saved order reverses them.
    $saved = [PageViewsWidget::class, PersonalDraftsWidget::class];
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($user, true, $saved, [], []);

    $editor = array_column(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->get('mountedActions.0.data')['widgets'], 'key');

    expect(array_values(array_intersect($editor, $saved)))->toBe($saved);
});

it('edits the dashboard in a Show tab and an Order tab that only lists what is ticked', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    // The earlier editor never offered these three, so a saved layout has to hide them explicitly.
    $store->saveDashboardPreferences($user, true, [PersonalDraftsWidget::class, DashboardRecentChangesTable::class], [DashboardAlertsFilamentWidget::class, DashboardKpisFilamentWidget::class, UrgentSummaryWidget::class], [PersonalDraftsWidget::class => 'wide']);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $form = $component->get('mountedActions.0.data');
    $ticked = fn (array $data): array => array_merge(...array_map(static fn (string $group): array => $data['selected_' . $group] ?? [], ['work', 'content', 'performance', 'system', 'extensions']));
    $rows = fn (): array => array_column(array_values($component->get('mountedActions.0.data.widgets')), 'key');

    // The Order tab holds exactly the ticked widgets, never one that is switched off.
    expect($rows())->toEqualCanonicalizing($ticked($form))
        ->and($rows())->toBe([PersonalDraftsWidget::class, DashboardRecentChangesTable::class])
        ->and($rows())->not->toContain(PublishingHealthWidget::class);

    // Ticking a widget appends it to the end; unticking removes its row and keeps the others in place.
    $component->set('mountedActions.0.data.selected_content', [...$form['selected_content'], RecentlyUpdatedWidget::class]);
    expect($rows())->toBe([PersonalDraftsWidget::class, DashboardRecentChangesTable::class, RecentlyUpdatedWidget::class]);
    $component->set('mountedActions.0.data.selected_work', []);
    expect($rows())->toBe([DashboardRecentChangesTable::class, RecentlyUpdatedWidget::class]);
    $component->set('mountedActions.0.data.selected_work', [PersonalDraftsWidget::class]);
    $kept = collect($component->get('mountedActions.0.data.widgets'))->firstWhere('key', PersonalDraftsWidget::class);
    expect($rows())->toBe([DashboardRecentChangesTable::class, RecentlyUpdatedWidget::class, PersonalDraftsWidget::class])
        ->and($kept['size'])->toBe('wide');

    // Only widgets that take a size get the Standard or Wide choice.
    $modal = $component->getMountedActionModalHtml();
    $sizeable = collect($component->get('mountedActions.0.data.widgets'))
        ->filter(fn (array $row, string $itemKey): bool => str_contains((string) $modal, 'widgets.' . $itemKey . '.size'))
        ->pluck('key')->values()->all();
    expect($sizeable)->toBe([RecentlyUpdatedWidget::class, PersonalDraftsWidget::class]);

    // Every offered widget has its own name.
    $labels = array_values(workFirstEditorWidgetNames($modal));
    expect($labels)->not->toBeEmpty()->toBe(array_values(array_unique($labels)));

    // The group headings count what is ticked, and the Order tab only shows its empty text when nothing is.
    $html = fn (): string => $component->getMountedActionModalHtml();
    expect($html())->toContain('Work (1 of ')
        ->toContain('Content (2 of ')
        ->not->toContain((string) __('capell-admin::dashboard.editor_order_empty'));
    $component->set('mountedActions.0.data.selected_work', []);
    expect($html())->toContain('Work (0 of ');
    $component->set('mountedActions.0.data.selected_content', []);
    expect($rows())->toBe([])
        ->and($html())->toContain((string) __('capell-admin::dashboard.editor_order_empty'));
    $component->set('mountedActions.0.data.selected_work', [PersonalDraftsWidget::class]);
    $component->set('mountedActions.0.data.selected_content', [DashboardRecentChangesTable::class, RecentlyUpdatedWidget::class]);

    // Saving what the two tabs show keeps the tick boxes and the order in step.
    $component->callMountedAction()->assertRedirect();
    expect($store->dashboardLayout($user->refresh(), true))->toContain(RecentlyUpdatedWidget::class)
        ->and($store->dashboardOptions($user, true)['hidden'])->toContain(PublishingHealthWidget::class)
        ->not->toContain(RecentlyUpdatedWidget::class);
});

it('adds the group to a widget name that another widget already uses', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => ['label' => 'Recent changes']]);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);

    // The editor lists both under their longer names.
    $labels = workFirstEditorWidgetNames(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml());

    expect($labels[DashboardRecentChangesTable::class])->toBe('Recent changes (Content)')
        ->and($labels[WorkFirstMetadataFixtureWidget::class])->toBe('Recent changes (Extensions)')
        ->and(array_values($labels))->toBe(array_values(array_unique($labels)));
});

it('adds the group to a widget name that matches the Page views widget', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    config()->set('capell-admin.dashboard.work_first.widget_metadata', [WorkFirstMetadataFixtureWidget::class => ['label' => 'Page views']]);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);

    $labels = workFirstEditorWidgetNames(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml());

    expect($labels[PageViewsWidget::class])->toBe('Page views (Performance)')
        ->and($labels[WorkFirstMetadataFixtureWidget::class])->toBe('Page views (Extensions)')
        ->and(array_values($labels))->toBe(array_values(array_unique($labels)));
});

it('gives every widget on the default dashboard a readable name without a numbered fallback', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $labels = workFirstEditorWidgetNames(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml());

    expect($labels[DashboardTrafficChart::class] ?? null)->toBe('Page views over time')
        ->and($labels[PageViewsWidget::class] ?? null)->toBe('Page views')
        ->and(array_values($labels))->toBe(array_values(array_unique($labels)));

    foreach ($labels as $label) {
        expect($label)->not->toMatch('/\(\d+\)$/');
    }
});

it('names the traffic and top pages widgets in Edit dashboard exactly as their cards are headed', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $labels = workFirstEditorWidgetNames(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml());

    expect($labels[DashboardTrafficChart::class])->toBe('Page views over time')
        ->toBe(DashboardTrafficChart::cardHeading())
        ->and($labels[DashboardTopPagesTable::class])->toBe('Top pages')
        ->toBe(DashboardTopPagesTable::cardHeading());
});

it('lists a widget that is not set up yet as disabled with its reason, so Check all skips it', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);

    $component = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $xpath = new DOMXPath(DomParser::new($component->getMountedActionModalHtml())->getDocument());
    $inputs = static function (string $class) use ($xpath): DOMNodeList {
        $found = $xpath->query('//input[@type="checkbox"][@value=' . "'" . $class . "'" . ']');
        assert($found instanceof DOMNodeList);

        return $found;
    };

    // Filament's Check all skips disabled boxes, so an unconfigured widget stays unticked.
    $popular = $inputs(PopularPagesWidget::class);
    $drafts = $inputs(PersonalDraftsWidget::class);
    expect($popular->length)->toBe(1)
        ->and($drafts->length)->toBe(1);
    $popularBox = $popular->item(0);
    $draftsBox = $drafts->item(0);
    assert($popularBox instanceof DOMElement && $draftsBox instanceof DOMElement);
    expect($popularBox->hasAttribute('disabled'))->toBeTrue()
        ->and($draftsBox->hasAttribute('disabled'))->toBeFalse()
        ->and($component->getMountedActionModalHtml())->toContain(__('capell-admin::dashboard.work_first_requirements_rankings'))
        ->and($component->getMountedActionModalHtml())->toContain('toggleAllCheckboxes()');

    // A submitted tick for it is refused, so nothing is saved.
    $form = $component->get('mountedActions.0.data');
    $form['selected_performance'][] = PopularPagesWidget::class;
    $form['widgets'][] = ['key' => PopularPagesWidget::class, 'size' => 'standard'];
    Livewire::test(CapellDashboard::class)->callAction('editWorkFirstLayout', data: $form);
    expect($store->dashboardLayout($user, true))->toBeNull();
});

it('puts Reset to default in the Edit dashboard footer, not the menu', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardPreferences($user, true, [PersonalDraftsWidget::class], [], []);

    $component = Livewire::test(CapellDashboard::class);
    $header = array_values($component->instance()->getCachedHeaderActions());
    expect(array_keys($header[1]->getFlatActions()))->not->toContain('resetDashboard');

    expect($component->mountAction('editWorkFirstLayout')->getMountedActionModalHtml())->toContain(__('capell-admin::dashboard.reset_to_default'));
});
