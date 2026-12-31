<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Fixtures\ListKit\ListKitFixturePage;
use Capell\Admin\Tests\Fixtures\ListKit\ListKitFixtureResource;
use Capell\Admin\Tests\Fixtures\ListKit\RenderedListKitTiles;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

function renderListKitTiles(): Testable
{
    return Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class]);
}

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
    ListKitFixtureResource::$chartCalls = 0;
    ListKitFixtureResource::$chartValues = null;
});

it('renders the tiles, chart, collapsed filters and one header menu on a list that adopts the kit', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    Livewire::test(ListKitFixturePage::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->assertSeeLivewire(ListKitChartWidget::class)
        ->assertSeeHtml('x-show="areFiltersOpen"')
        ->assertSeeText('Fixture primary')
        ->assertSeeText(__('capell-admin::list_kit.more_actions'));
});

it('renders no tiles or chart on the list while resource statistics are switched off', function (): void {
    $settings = AdminSettings::instance();
    $settings->show_resource_statistics = false;
    $settings->save();

    Livewire::test(ListKitFixturePage::class)
        ->assertSuccessful()
        ->assertDontSeeLivewire(ListKitStatsWidget::class)
        ->assertDontSeeLivewire(ListKitChartWidget::class);
});

it('renders each declared tile with its count and a link carrying its filter', function (): void {
    PageUrl::factory()->redirect()->count(2)->create(['status' => true]);
    PageUrl::factory()->redirect()->createOne(['status' => false]);

    $widget = renderListKitTiles()->assertSeeHtml('filters%5Bstatus%5D%5Bvalue%5D=0');

    expect(RenderedListKitTiles::counts($widget->html()))->toBe(['Everything' => '3', 'Switched off' => '1']);
});

it('draws the tiles as one low row, which scrolls sideways on a phone', function (): void {
    PageUrl::factory()->redirect()->createOne(['status' => false]);

    $html = renderListKitTiles()->html();
    $css = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/css/capell-admin.css');

    expect(substr_count($html, ListKitStatsWidget::TILE_CLASS . '"') + substr_count($html, ListKitStatsWidget::TILE_CLASS . ' '))->toBe(2)
        ->and($html)->toMatch('/class="' . ListKitStatsWidget::TILES_CLASS . ' fi-sc-section">.*class="fi-section-content /s')
        ->and($css)->toMatch('/\.' . ListKitStatsWidget::TILE_CLASS . ' \.fi-wi-stats-overview-stat-content \{[^}]*display: flex;/')
        ->and($css)->toMatch('/\.' . ListKitStatsWidget::TILES_CLASS . ' \.fi-section-content \{[^}]*overflow-x: auto;[^}]*scroll-snap-type: x mandatory;/');
});

it('keeps the button of closed filters in the search row, without a row of its own', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/css/capell-panel.css');

    expect($css)->toMatch('/\.fi-ta-filters-above-content-ctn:not\(\.fi-open\):has\(\s*\+ \.fi-ta-header-toolbar[^{]*\{[^}]*height: 0;/');
});

it('opens the list showing only the rows a tile counted when its link is followed', function (): void {
    $on = PageUrl::factory()->redirect()->count(2)->create(['status' => true]);
    $off = PageUrl::factory()->redirect()->createOne(['status' => false]);

    $query = RenderedListKitTiles::linkQuery(renderListKitTiles()->html(), 'Switched off');

    expect($query)->toBe(['filters' => ['status' => ['value' => '0']]]);

    Livewire::withQueryParams($query)
        ->test(ListKitFixturePage::class)
        ->assertCanSeeTableRecords([$off])
        ->assertCanNotSeeTableRecords($on);
});

it('serves tile counts from the cache for 60 seconds', function (): void {
    PageUrl::factory()->redirect()->createOne(['status' => true]);
    expect(RenderedListKitTiles::counts(renderListKitTiles()->html()))->toBe(['Everything' => '1', 'Switched off' => '0']);

    PageUrl::factory()->redirect()->count(6)->create(['status' => true]);
    expect(RenderedListKitTiles::counts(renderListKitTiles()->html()))->toBe(['Everything' => '1', 'Switched off' => '0']);

    $this->travel(61)->seconds();
    expect(RenderedListKitTiles::counts(renderListKitTiles()->html()))->toBe(['Everything' => '7', 'Switched off' => '0']);
});

it('renders no tiles for a class that does not declare the kit or for an actor who cannot list it', function (): void {
    PageUrl::factory()->redirect()->createOne();

    Livewire::test(ListKitStatsWidget::class, ['resource' => PageUrl::class])
        ->assertDontSeeText('Everything');

    test()->actingAs(test()->createUser());

    Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertDontSeeText('Everything');
});

it('draws the declared chart once per cache window', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    PageUrl::factory()->redirect()->count(3)->create();

    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertSeeText('Fixture chart');
    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class]);

    expect(ListKitFixtureResource::$chartCalls)->toBe(1);
});

/** @return Collection<int, mixed> */
function filterFormOf(Testable $list): Collection
{
    return collect($list->instance()->getTableFiltersForm()->getComponents());
}

function moreFiltersOf(Testable $list): ?Section
{
    return filterFormOf($list)->whereInstanceOf(Section::class)->first();
}

it('keeps four filters in sight and the rest closed under "More filters"', function (string $page, array $inSight): void {
    // Site is offered where there is a second one, and language where a site has a second one.
    Site::factory()->create();
    Site::factory()->withTranslations(Language::factory()->count(2)->create())->create();

    $list = Livewire::test($page)->assertSuccessful();

    expect(filterFormOf($list)->whereInstanceOf(Group::class)->map->getKey(isAbsolute: false)->values()->all())->toBe($inSight)
        ->and(moreFiltersOf($list)?->isCollapsed())->toBeTrue();
})->with([
    'pages' => [ListPages::class, ['site_id', 'blueprint_id', 'publish_status', 'needs_attention']],
    'media' => [ListMedia::class, ['collection_name', 'mime_group', 'size_band', 'model_type']],
    'redirects' => [ManageRedirects::class, ['status_code', 'is_manual', 'site_id', 'language_id']],
]);

it('opens "More filters" while a filter inside it is in use, and that filter still works', function (): void {
    $sites = Site::factory()->count(2)->create();
    $kept = Page::factory()->site($sites[0])->createOne();
    $other = Page::factory()->site($sites[1])->createOne();

    $list = Livewire::test(ListPages::class)
        ->filterTable('layout_id', $kept->layout_id)
        ->assertCanSeeTableRecords([$kept])
        ->assertCanNotSeeTableRecords([$other]);

    expect(moreFiltersOf($list)?->isCollapsed())->toBeFalse();
});

it('shows every filter of a list that has five or fewer', function (): void {
    expect(moreFiltersOf(Livewire::test(ListUsers::class)->assertSuccessful()))->toBeNull();
});

it('shows the chart open', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    PageUrl::factory()->redirect()->count(3)->create();

    $html = Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class])->html();

    expect($html)->toContain('Fixture chart')->not->toMatch('/isCollapsed:\s+true/');
});

it('leaves out a chart whose bars are all zero', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    ListKitFixtureResource::$chartValues = [0, 0.0];

    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertDontSeeText('Fixture chart');
});

it('adds the tiles of packages to the row, for the site the list shows', function (): void {
    app()->instance('tests.list-tile', new class implements ListTileExtender
    {
        public function tiles(string $resource, ?int $siteId): array
        {
            return $resource === ListKitFixtureResource::class ? [Stat::make('Unread messages', '3')->description('2 on site ' . $siteId)->url('/messages')] : [];
        }

        public function filters(string $resource): array
        {
            return $resource === ListKitFixtureResource::class ? [Filter::make('unread')] : [];
        }
    });
    app()->tag(['tests.list-tile'], ListTileExtender::TAG);

    Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class, 'chosenSiteId' => 7])
        ->assertSeeInOrder(['Unread messages', '3', '2 on site 7'])
        ->assertSeeHtml('href="/messages"');
    Livewire::test(ListKitStatsWidget::class, ['resource' => PageResource::class])->assertDontSeeText('Unread messages');

    expect(array_map(static fn (BaseFilter $filter): string => $filter->getName(), ListKit::addedFilters(ListKitFixtureResource::class)))->toBe(['unread'])
        ->and(ListKit::addedFilters(PageResource::class))->toBe([]);
});

it('leaves the chart away until it is wanted', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListKitFixturePage::class)
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->assertDontSeeLivewire(ListKitChartWidget::class);
});
