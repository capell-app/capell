<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    config()->set('capell-admin.dashboard.guided_setup.redirect', false);
});

it('replaces empty lists with one line pointing at New page, the header primary action', function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->page()->default()->createOne();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    Livewire::test(CapellDashboard::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::dashboard.work_first_nothing_waiting'))
        ->assertDontSee(__('capell-admin::dashboard.scheduled_empty'))
        ->assertDontSeeLivewire(DashboardRecentChangesTable::class)
        ->assertDontSeeLivewire(DashboardApprovalsTable::class)
        ->assertDontSeeLivewire(DashboardScheduledPublishingTable::class)
        ->assertDontSeeLivewire(PersonalDraftsWidget::class)
        ->assertActionVisible('create');
});

it('shows a list once it has something in it', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Page::factory()->site($site)->createOne(['name' => 'Recently edited']);

    Livewire::test(CapellDashboard::class)
        ->assertSuccessful()
        ->assertSeeLivewire(DashboardRecentChangesTable::class)
        ->assertDontSee(__('capell-admin::dashboard.work_first_nothing_waiting'));
});

it('keeps the page, who changed it and when on a phone, moving status and site to wider screens', function (): void {
    // Catches: all five columns showing at 390 wide, pushing "Changed by" and "Changed" off the right edge.
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Page::factory()->site($site)->createOne(['name' => 'Recently edited']);

    $headers = ['phone' => [], 'wider' => []];

    foreach (domElements(domXPath(Livewire::test(DashboardRecentChangesTable::class)->html()), '//th[contains(@class, "fi-ta-header-cell")]') as $header) {
        $headers[str_contains($header->getAttribute('class'), ':fi-visible') ? 'wider' : 'phone'][] = trim((string) preg_replace('/\s+/', ' ', $header->textContent));
    }

    expect($headers['phone'])->toBe(['Page', 'Changed by', 'Changed'])
        ->and($headers['wider'])->toBe(['Status', 'Site']);
});

it('takes the site from the header switcher and offers no site filter of its own', function (): void {
    test()->actingAsAdmin();
    Site::factory()->withTranslations()->createOne(['default' => true]);
    $chosen = Site::factory()->withTranslations()->createOne(['default' => false]);

    Livewire::test(CapellDashboard::class)
        ->assertSet('filters.site_id', null)
        ->assertFormFieldDoesNotExist('site_id', 'filtersForm');

    session()->put('capell.current_site_id', $chosen->id);

    Livewire::test(CapellDashboard::class)
        ->assertSet('filters.site_id', $chosen->id)
        // A site picked anywhere but the header does not stick.
        ->set('filters.site_id', 999999)
        ->assertSet('filters.site_id', $chosen->id);
});

it('ignores a header site the person cannot reach', function (): void {
    test()->actingAsAdmin();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    session()->put('capell.current_site_id', 999999);

    Livewire::test(CapellDashboard::class)->assertSet('filters.site_id', null);
});

it('creates a draft page from the dashboard and opens the editor', function (): void {
    test()->actingAsAdmin();
    $type = Blueprint::factory()->page()->default()->createOne(['name' => 'Default']);
    $site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();

    $component = Livewire::test(CapellDashboard::class)
        ->callAction('create', ['name' => 'Spring news'])
        ->assertHasNoActionErrors();

    $page = Page::query()->where('name', 'Spring news')->sole();
    $component->assertRedirect(GetEditPageResourceUrlAction::run($page));

    expect($page->site_id)->toBe($site->id)
        ->and($page->blueprint_id)->toBe($type->id)
        ->and(PagePublishSentinel::isDraftValue($page->visible_from))->toBeTrue();
});

it('hides New page when there is no page type to create', function (): void {
    test()->actingAsAdmin();
    Site::factory()->withTranslations()->createOne(['default' => true]);

    Livewire::test(CapellDashboard::class)->assertActionHidden('create');
});
