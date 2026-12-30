<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Tests\Fixtures\ListKit\RenderedListKitTiles;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

function renderPageListTiles(): string
{
    return Livewire::test(ListKitStatsWidget::class, ['resource' => AdminSurfaceLookup::resource(ResourceEnum::Page)])->html();
}

/**
 * A page no list kit tile flags: a meta description, a live parent and a usable layout.
 *
 * @param  array<string, mixed>  $attributes
 */
function healthyListKitPage(array $attributes = []): Page
{
    return Page::factory()
        ->withTranslations(data: ['meta' => ['description' => 'Opening hours and directions.']])
        ->createOne($attributes);
}

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
});

it('shows the list kit tiles and collapsed filters above the Pages list', function (): void {
    Livewire::test(ListPages::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->assertSeeHtml('x-show="areFiltersOpen"');
});

it('opens the Pages list showing only drafts when the Draft tile is followed', function (): void {
    $drafts = collect([
        healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]),
        healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]),
    ]);
    $published = healthyListKitPage(['visible_from' => now()->subDay()]);
    $scheduled = healthyListKitPage(['visible_from' => now()->addWeek()]);

    $html = renderPageListTiles();

    expect(RenderedListKitTiles::counts($html))->toMatchArray(['Draft' => '2', 'Scheduled' => '1', 'Needs attention' => '0']);

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Draft'))
        ->test(ListPages::class)
        ->assertCanSeeTableRecords($drafts)
        ->assertCanNotSeeTableRecords([$published, $scheduled]);
});

it('counts pages needing attention and lists exactly those when the tile is followed', function (): void {
    $healthy = healthyListKitPage();
    $noDescription = Page::factory()->withTranslations(data: ['meta' => ['description' => '']])->createOne();
    $noLayout = healthyListKitPage();
    $noLayout->layout->delete();

    $parent = healthyListKitPage(['site_id' => $healthy->site_id]);
    $orphan = healthyListKitPage(['site_id' => $healthy->site_id, 'parent_id' => $parent->getKey()]);
    // As after restoring a child page while its parent stays deleted.
    Page::query()->whereKey($parent->getKey())->update(['deleted_at' => now()]);

    $html = renderPageListTiles();

    expect(RenderedListKitTiles::counts($html)['Needs attention'])->toBe('3');

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Needs attention'))
        ->test(ListPages::class)
        ->assertCanSeeTableRecords([$noDescription, $noLayout, $orphan])
        ->assertCanNotSeeTableRecords([$healthy]);
});

it('explains the Needs attention tile in words and does not paint it as an error', function (): void {
    Page::factory()->withTranslations(data: ['meta' => ['description' => '']])->createOne();

    $html = renderPageListTiles();

    expect($html)->toContain(__('capell-admin::table.page_needs_attention_hint'))
        ->and(__('capell-admin::table.page_needs_attention_hint'))->not->toBe('capell-admin::table.page_needs_attention_hint')
        ->and($html)->toContain('fi-color-warning')
        ->and($html)->not->toContain('fi-color-danger');
});

it('keeps an empty Needs attention tile quiet, with no hint', function (): void {
    // Bug caught: the hint showed under a 0 count, which is noise on a healthy site.
    $html = renderPageListTiles();

    expect(RenderedListKitTiles::counts($html)['Needs attention'])->toBe('0')
        ->and($html)->not->toContain(__('capell-admin::table.page_needs_attention_hint'));
});

it('keeps New page as the one primary action and puts contributed actions in the More actions menu', function (): void {
    // New page shows only when there is a page type to create.
    Blueprint::factory()->page()->default()->createOne();
    app()->bind('test-pages-header-extender', fn (): ResourceHeaderActionExtender => new class implements ResourceHeaderActionExtender
    {
        public function supports(string $pageClass): bool
        {
            return $pageClass === ListPages::class;
        }

        /** @return array<int, Action> */
        public function actions(): array
        {
            return [Action::make('sitemap')->label('Sitemap')];
        }
    });
    app()->tag(['test-pages-header-extender'], ResourceHeaderActionExtender::TAG);

    $headerActions = collect(Livewire::test(ListPages::class)->assertSuccessful()->instance()->getCachedHeaderActions());

    $topLevel = $headerActions->reject(fn (object $action): bool => $action instanceof ActionGroup)->map(fn (Action $action): ?string => $action->getName())->values()->all();
    $menu = $headerActions->filter(fn (object $action): bool => $action instanceof ActionGroup)->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))->all();

    expect($topLevel)->toBe(['create'])
        ->and($menu)->toContain('sitemap');
});

it('collapses the Pages filters above the list', function (): void {
    $table = Livewire::test(ListPages::class)->assertSuccessful()->instance()->getTable();

    expect($table->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible);
});

it('counts only the chosen site above the list, and keeps that site when a tile is followed', function (string $choose): void {
    $here = healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]);
    $elsewhere = healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]);
    $site = $here->site_id;
    expect($elsewhere->site_id)->not->toBe($site);

    $list = Livewire::test(ListPages::class);
    $list = $choose === 'tab' ? $list->set('activeTab', (string) $site) : $list->filterTable('site_id', $site);

    $html = Livewire::test(ListKitStatsWidget::class, $list->instance()->getWidgetData())->html();

    expect(RenderedListKitTiles::counts($html)['Draft'])->toBe('1');

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Draft'))
        ->test(ListPages::class)
        ->assertCanSeeTableRecords([$here])
        ->assertCanNotSeeTableRecords([$elsewhere]);
})->with(['by its tab' => 'tab', 'by the filter' => 'filter']);

it('counts nothing of a site the person may not see, even when that site is chosen', function (): void {
    $own = healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]);
    $hidden = healthyListKitPage(['visible_from' => PublishSentinel::draftValue()]);
    $permissions = ['ViewAny:Page', 'View:Page'];
    array_map(static fn (string $name): mixed => Permission::findOrCreate($name, 'web'), $permissions);
    $user = test()->createUserWithPermission($permissions);
    $user->assignedSiteIds = collect([$own->site_id]);

    test()->actingAs($user);

    $count = static fn (?int $site): string => RenderedListKitTiles::counts(Livewire::test(ListKitStatsWidget::class, [
        'resource' => AdminSurfaceLookup::resource(ResourceEnum::Page),
        'chosenSiteId' => $site,
    ])->html())['Draft'];

    expect([$count(null), $count($own->site_id), $count($hidden->site_id)])->toBe(['1', '1', '0']);
});
