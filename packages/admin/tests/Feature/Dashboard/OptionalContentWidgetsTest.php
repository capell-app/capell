<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardContentTilesAction;
use Capell\Admin\Actions\Dashboard\BuildRecentlyUpdatedAction;
use Capell\Admin\Data\Dashboard\DashboardRecentlyUpdatedItemData;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RecentlyUpdatedWidget;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class);

it('counts and lists only pages within the selected site', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Draft here', 'visible_from' => PublishSentinel::draftValue()]);
    Page::factory()->createOne(['site_id' => $otherSite->id, 'name' => 'Other site', 'visible_from' => now()->subDay()]);
    $actor = test()->authenticatedUser();
    $counts = collect(BuildDashboardContentTilesAction::run($actor, $site->id))->pluck('count', 'key');
    $data = resolve(BuildRecentlyUpdatedAction::class)->handle($actor, $site->id, null, 5);
    $items = $data->items;

    expect($counts['drafts'])->toBe(1)->and($counts['published'])->toBe(0)
        ->and(array_map(static fn (DashboardRecentlyUpdatedItemData $item): string => $item->title, $items))->toBe(['Draft here'])
        ->and($items[0]->siteName)->toBe($site->name)->and($data->total)->toBe(1);
});

it('names a change no person made the way version history does, not "Unknown editor"', function (): void {
    // Catches: seeded pages listed as "Updated by Unknown editor" while their history credits "Seed or import".
    $site = Site::factory()->createOne();
    $seeded = Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Seeded page']);
    $console = Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Console page']);
    Page::query()->whereKey([$seeded->id, $console->id])->update(['updated_by' => null]);
    PageRevision::query()->create(['page_uuid' => $seeded->uuid, 'version' => 1, 'summary' => 'Seeded', 'is_rollback' => false, 'source' => PageVersionSource::Import->value, 'occurred_at' => now()]);
    // The console page was seeded, then saved outside the admin: only its latest version counts.
    PageRevision::query()->create(['page_uuid' => $console->uuid, 'version' => 1, 'summary' => 'Seeded', 'is_rollback' => false, 'source' => PageVersionSource::Import->value, 'occurred_at' => now()]);
    PageRevision::query()->create(['page_uuid' => $console->uuid, 'version' => 2, 'summary' => 'Saved', 'is_rollback' => false, 'source' => PageVersionSource::Edit->value, 'occurred_at' => now()]);
    test()->actingAsAdmin();

    $editors = collect(resolve(BuildRecentlyUpdatedAction::class)->handle(test()->authenticatedUser(), $site->id, null, 5)->items)
        ->mapWithKeys(static fn (DashboardRecentlyUpdatedItemData $item): array => [$item->title => $item->editor])
        ->all();

    expect($editors)->toHaveCount(2)
        ->and($editors['Seeded page'] ?? null)->toBe('Seed or import')
        ->and($editors['Console page'] ?? null)->toBe('System');
});

it('disables optional widget requests when switched off', function (): void {
    test()->actingAsAdmin();
    config()->set('capell-admin.dashboard.work_first.widgets', ['content_status' => false, 'recently_updated' => false]);
    expect(ContentStatusWidget::canView())->toBeFalse()->and(RecentlyUpdatedWidget::canView())->toBeFalse()
        ->and((new ContentStatusWidget)->tiles())->toBe([])->and((new RecentlyUpdatedWidget)->data()->items)->toBe([]);
});

it('shows the content status tiles by default and offers the other content widgets without adding them', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $editor = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout');
    $offered = domXPath($editor->getMountedActionModalHtml());

    expect($editor->get('mountedActions.0.data.selected_content'))->toContain(ContentStatusWidget::class)
        ->not->toContain(RecentlyUpdatedWidget::class)
        ->and(domCount($offered, '//input[@type="checkbox"][@value="' . RecentlyUpdatedWidget::class . '"][not(@disabled)]'))->toBe(1);
});
