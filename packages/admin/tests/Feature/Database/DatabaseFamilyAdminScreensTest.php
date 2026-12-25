<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardAnalyticsSnapshotAction;
use Capell\Admin\Actions\HeaderNavigation\SearchHeaderNavigationPagesAction;
use Capell\Admin\Actions\Pages\BuildPageMoveTargetOptionsAction;
use Capell\Admin\Filament\Components\Forms\UserSelect;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\PageUrls\Pages\ManagePageUrls;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\RelationManagers\SiteDomainsRelationManager;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Actions\Metrics\StoreMetricDailyRollupAction;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Enums\Metrics\MetricPointState;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Tables\Contracts\HasTable;
use Livewire\Livewire;

/*
 * Admin queries that one database accepts and another refuses. The portability cells run this file on every
 * advertised database, so each of these fails there, on PostgreSQL, when its query goes back.
 */

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('opens every list and searches it for a word', function (): void {
    Page::factory()->withTranslations()->createOne();
    Page::factory()->withTranslations()->createOne();
    $searched = 0;

    $this->get(Filament::getDefaultPanel()->getUrl() ?? '')->assertOk();

    foreach (Filament::getDefaultPanel()->getResources() as $resource) {
        $list = Livewire::test($resource::getPages()['index']->getPage())->assertOk();
        $component = $list->instance();

        if ($component instanceof HasTable && $component->getTable()->isSearchable()) {
            $list->call('loadTable')->set('tableSearch', 'home')->assertOk();
            $searched++;
        }
    }

    expect($searched)->toBeGreaterThan(5);
});

it('finds a record by its number and nothing by a word that is not one', function (): void {
    $page = Page::factory()->createOne(['name' => 'Harbour']);

    Livewire::test(ListPages::class)
        ->toggleAllTableColumns()
        ->searchTable((string) $page->getKey())
        ->assertCanSeeTableRecords([$page])
        ->searchTable('12 pigeons')
        ->assertCountTableRecords(0)
        ->searchTable('99999999999999999999')
        ->assertCountTableRecords(0);
});

it('offers every language on the tab for all sites and the languages of a site on its own', function (): void {
    $english = Language::factory()->createOne(['name' => 'English']);
    $welsh = Language::factory()->createOne(['name' => 'Welsh']);
    $site = Site::factory()->withTranslations($english)->createOne();
    Site::factory()->withTranslations($welsh)->createOne();
    $offered = static function (string $tab): array {
        $list = Livewire::test(ListPages::class)->call('loadTable')->set('activeTab', $tab)->assertOk()->instance();
        assert($list instanceof ListPages);
        $languages = $list->getTableFiltersForm()->getFlatFields()['filter.language_id'] ?? null;
        assert($languages instanceof Select);

        return array_values($languages->getOptions());
    };

    expect($offered('all'))->toContain('English', 'Welsh')
        ->and($offered((string) $site->getKey()))->toContain('English')->not->toContain('Welsh');
});

it('gives a new page the default site when no site was chosen', function (): void {
    $site = Site::factory()->createOne(['default' => true]);
    $data = ['site_id' => '', 'name' => 'Harbour'];

    PageResource::mutateFormDataBeforeCreate($data);

    expect($data['site_id'])->toBe($site->getKey());
});

it('adds up the page views held in daily totals', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00 UTC'));
    $site = Site::factory()->createOne();
    $definition = resolve(ActivityBucketsDailyMetricsCollector::class)->definitions()[0];

    foreach (['2026-11-26' => 9, '2026-11-27' => 11] as $day => $views) {
        $run = resolve(StoreMetricCollectionRunAction::class)->execute(
            day: $day,
            ownerPackage: $definition->identity->ownerPackage,
            collectorKey: $definition->identity->collectorKey,
            definitionHash: $definition->semanticHash(),
            status: MetricCollectionRunStatus::Started,
            startedAt: CarbonImmutable::parse($day . ' 23:59:59', 'UTC'),
        );
        resolve(StoreMetricDailyRollupAction::class)->execute(
            run: $run,
            definition: $definition,
            day: $day,
            scope: MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC'),
            state: MetricPointState::Present,
            value: MetricValueData::integer($views),
            siteId: (int) $site->getKey(),
        );
    }

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)->handle(test()->authenticatedUser(), 'this_week');

    expect($snapshot->totalViews)->toBe(20);
});

it('lists media with the number of places that use it', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $page = Page::factory()->createOne();
    $used = Media::factory()->model($page)->createOne(['name' => 'Harbour']);
    $unused = Media::factory()->model($page->site)->createOne(['name' => 'Lighthouse', 'collection_name' => 'uploads']);
    AssetAttachment::query()->create([
        'related_type' => $page->getMorphClass(), 'related_id' => $page->getKey(),
        'asset_type' => $used->getMorphClass(), 'asset_id' => $used->getKey(),
        'order' => 1,
    ]);

    Livewire::test(ListMedia::class)
        ->assertOk()
        ->assertTableColumnStateSet('usage_count', 1, $used)
        ->assertTableColumnStateSet('usage_count', 0, $unused);
});

it('finds records whatever the case of the typed words', function (): void {
    $page = Page::factory()->withTranslations(null, ['title' => 'Harbour Guide'])->createOne(['name' => 'Harbour Guide']);
    $moved = Page::factory()->site($page->site)->createOne(['name' => 'Lighthouse']);
    $theme = Theme::factory()->createOne(['name' => 'Harbour Theme']);
    $actor = test()->authenticatedUser();
    $actor->forceFill(['name' => 'Ada Lovelace'])->save();
    $pageUrl = $page->pageUrls()->firstOrFail();

    Livewire::test(ListPages::class)->searchTable('HARBOUR gui')->assertCanSeeTableRecords([$page]);
    Livewire::test(ListPages::class)->searchTable(strtoupper($pageUrl->full_url))->assertCanSeeTableRecords([$page]);
    Livewire::test(SiteDomainsRelationManager::class, ['ownerRecord' => $page->site, 'pageClass' => EditSite::class])
        ->searchTable(strtoupper($pageUrl->siteDomain->full_url))
        ->assertCanSeeTableRecords([$pageUrl->siteDomain]);
    Livewire::test(ManageThemes::class)->searchTable('HARBOUR the')->assertCanSeeTableRecords([$theme]);
    Livewire::test(ManagePageUrls::class)->searchTable(strtoupper($pageUrl->url))->assertCanSeeTableRecords([$pageUrl]);
    Livewire::test(ManagePageUrls::class)->searchTable(strtoupper($pageUrl->full_url))->assertCanSeeTableRecords([$pageUrl]);

    expect(PageResource::getGlobalSearchResults('HARBOUR'))->toHaveCount(1)
        ->and(array_keys(BuildPageMoveTargetOptionsAction::run(Page::query()->whereKey($moved->getKey())->get(), $actor, 'HARBOUR')))->toContain($page->getKey())
        ->and(SearchHeaderNavigationPagesAction::run($actor, 'HARBOUR')->paths)->toHaveCount(1)
        ->and(PageResource::getGlobalSearchResults(strtoupper($pageUrl->url)))->toHaveCount(1)
        ->and(new ReflectionMethod(ThemesTable::class, 'siteOptions')->invoke(null, strtoupper($page->site->name)))->toHaveKey($page->site->getKey())
        ->and(new ReflectionMethod(ThemesTable::class, 'pageOptions')->invoke(null, $page->site->getKey(), 'HARBOUR'))->toHaveKey($page->getKey())
        ->and(array_keys(UserSelect::make()->getSearchResults('ada l')))->toContain($actor->getKey());
});
