<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHealthSnapshot;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('redirect');

beforeEach(function (): void {
    Gate::policy(PageUrl::class, RedirectPolicy::class);

    foreach (['ViewAny:PageUrl', 'Import:PageUrl', 'Export:PageUrl'] as $permission) {
        Permission::findOrCreate($permission);
    }
});

it('hides redirect import and export actions from users without those permissions', function (): void {
    test()->actingAs(test()->createUserWithPermission('ViewAny:PageUrl'));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertActionDoesNotExist('importRedirects')
        ->assertActionHidden(ExportAction::class);
});

it('shows redirect import and export actions to users with the matching permissions', function (): void {
    test()->actingAs(test()->createUserWithPermission([
        'ViewAny:PageUrl',
        'Import:PageUrl',
        'Export:PageUrl',
    ]));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertActionVisible('importRedirects')
        ->assertActionVisible(ExportAction::class);
});

it('eager loads the target page while rendering automatic redirects', function (): void {
    test()->actingAsAdmin();

    $page = Page::factory()->createOne(['name' => 'Redirect target page']);

    PageUrl::factory()
        ->site($page->site)
        ->page($page)
        ->redirect()
        ->createOne();

    Model::preventLazyLoading();

    try {
        Livewire::test(ManageRedirects::class)
            ->assertSuccessful();
    } finally {
        Model::preventLazyLoading(false);
    }
});

it('can create a manual redirect with database-backed fields', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->mountAction(CreateAction::class)
        ->assertMountedActionModalSee(__('capell-admin::generic.redirect_target_url_info'));

    PageUrl::query()->create([
        'site_id' => $site->id,
        'language_id' => $language->id,
        'url' => '/old-page',
        'target_url' => '/new-page',
        'status_code' => RedirectStatusCodeEnum::Temporary->value,
        'notes' => 'Temporary campaign redirect.',
        'status' => false,
        'type' => UrlTypeEnum::Redirect->value,
        'is_manual' => true,
    ]);

    $redirect = PageUrl::query()->firstWhere('url', '/old-page');

    expect($redirect)
        ->not->toBeNull()
        ->and($redirect)
        ->site_id->toBe($site->id)
        ->language_id->toBe($language->id)
        ->target_url->toBe('/new-page')
        ->status_code->toBe(RedirectStatusCodeEnum::Temporary)
        ->notes->toBe('Temporary campaign redirect.')
        ->status->toBeFalse()
        ->type->toBe(UrlTypeEnum::Redirect)
        ->is_manual->toBeTrue();
});

it('can edit a manual redirect with database-backed fields', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();

    $redirect = PageUrl::factory()
        ->site($site)
        ->language($language)
        ->create([
            'url' => '/legacy',
            'target_url' => '/current',
            'status_code' => RedirectStatusCodeEnum::Permanent,
            'notes' => 'Original redirect.',
            'status' => true,
            'type' => UrlTypeEnum::Redirect,
            'is_manual' => true,
        ]);

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->callAction(
            TestAction::make(EditAction::class)->table($redirect),
            data: [
                'site_id' => $site->id,
                'language_id' => $language->id,
                'url' => '/legacy-updated',
                'target_url' => '/current-updated',
                'status_code' => RedirectStatusCodeEnum::Temporary->value,
                'notes' => 'Updated redirect.',
                'status' => '0',
                'type' => UrlTypeEnum::Redirect->value,
                'is_manual' => true,
            ],
        )
        ->assertHasNoFormErrors();

    expect($redirect->refresh())
        ->site_id->toBe($site->id)
        ->language_id->toBe($language->id)
        ->url->toBe('/legacy-updated')
        ->target_url->toBe('/current-updated')
        ->status_code->toBe(RedirectStatusCodeEnum::Temporary)
        ->notes->toBe('Updated redirect.')
        ->status->toBeFalse()
        ->type->toBe(UrlTypeEnum::Redirect)
        ->is_manual->toBeTrue();
});

it('mounts the create redirect action with query string defaults', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();

    $query = [
        'create_redirect' => true,
        'site_id' => $site->id,
        'language_id' => $language->id,
        'url' => '/missing-page',
        'target_url' => '/replacement',
        'status_code' => RedirectStatusCodeEnum::Temporary->value,
    ];

    test()->get(ManageRedirects::getUrl($query))->assertOk();

    Livewire::withQueryParams($query)
        ->test(ManageRedirects::class)
        ->assertActionMounted(CreateAction::class)
        ->assertActionDataSet([
            'site_id' => $site->id,
            'language_id' => $language->id,
            'url' => '/missing-page',
            'target_url' => '/replacement',
            'status_code' => RedirectStatusCodeEnum::Temporary->value,
        ])
        ->assertMountedActionModalSee(__('capell-admin::generic.redirect_target_url_info'));
});

it('ignores blank create redirect query string values', function (): void {
    test()->actingAsAdmin();

    test()->get(ManageRedirects::getUrl([
        'create_redirect' => true,
        'site_id' => 0,
        'language_id' => 0,
        'url' => '',
        'target_url' => '',
    ]))
        ->assertOk();
});

it('does not open the create modal without an explicit redirect handoff', function (): void {
    test()->actingAsAdmin();

    Livewire::withQueryParams(['url' => '/missing-page'])
        ->test(ManageRedirects::class)
        ->assertActionNotMounted();
});

it('does not open the redirect handoff for an actor without create permission', function (): void {
    test()->actingAs(test()->createUserWithPermission('ViewAny:PageUrl'));

    Livewire::withQueryParams(['create_redirect' => true, 'url' => '/missing-page'])
        ->test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertActionNotMounted();
});

it('shows a non-blocking chain advisory in the create form before saving and keeps direct rules quiet', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->createOne();
    $site = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();

    PageUrl::query()->create([
        'site_id' => $site->id,
        'language_id' => $language->id,
        'url' => '/middle',
        'target_url' => '/destination',
        'status_code' => RedirectStatusCodeEnum::Permanent->value,
        'status' => true,
        'type' => UrlTypeEnum::Redirect->value,
        'is_manual' => true,
    ]);

    $advice = __('capell::message.redirect_chain_detected', ['next_target' => '/destination']);

    Livewire::test(ManageRedirects::class)
        ->mountAction(CreateAction::class)
        ->fillForm([
            'site_id' => $site->id,
            'language_id' => $language->id,
            'url' => '/old',
            'target_url' => '/middle',
        ])
        ->assertMountedActionModalSee($advice)
        ->fillForm(['target_url' => '/direct'])
        ->assertMountedActionModalDontSee($advice)
        ->fillForm(['target_url' => '/middle'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(PageUrl::query()->where('url', '/old')->where('target_url', '/middle')->exists())->toBeTrue();
});

/**
 * The list's query string for a stat tile, as the tile links to it.
 *
 * @param  array<string, array<string, string>>  $filters
 * @return array<int|string, mixed>
 */
function redirectTileQuery(array $filters): array
{
    parse_str((string) parse_url(ListKit::listUrl(RedirectResource::class, $filters), PHP_URL_QUERY), $query);

    return $query;
}

it('counts redirects in stat tiles and links each tile to the matching filtered list', function (): void {
    test()->actingAsAdmin();
    Cache::flush();

    $page = Page::factory()->createOne();
    $active = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 4]);
    $inactive = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => false, 'hit_count' => 2]);
    $unused = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 0]);
    PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'deleted_at' => now()]);

    $widget = Livewire::test(ListKitStatsWidget::class, ['resource' => RedirectResource::class])
        ->assertSeeText(['All redirects', 'Active', 'Inactive', 'Never used'])
        ->assertDontSeeText('Needs attention')
        ->assertSeeHtml(e(ListKit::listUrl(RedirectResource::class, ['status' => ['value' => '1']])))
        ->assertSeeHtml(e(ListKit::listUrl(RedirectResource::class, ['hit_count_bucket' => ['value' => 'none']])));

    $instance = $widget->instance();
    assert($instance instanceof ListKitStatsWidget);
    $values = array_map(
        static fn (Stat $stat): string => is_scalar($value = $stat->getValue()) ? (string) $value : '',
        (array) new ReflectionMethod($instance, 'getStats')->invoke($instance),
    );

    expect($values)->toBe(['3', '2', '1', '1']);

    Livewire::withQueryParams(redirectTileQuery(['status' => ['value' => '1']]))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$active, $unused])
        ->assertCanNotSeeTableRecords([$inactive]);

    Livewire::withQueryParams(redirectTileQuery(['status' => ['value' => '0']]))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$inactive])
        ->assertCanNotSeeTableRecords([$active, $unused]);

    Livewire::withQueryParams(redirectTileQuery(['hit_count_bucket' => ['value' => 'none']]))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$unused])
        ->assertCanNotSeeTableRecords([$active, $inactive]);
});

it('offers a needs-attention tile once health checks ran and filters to chains and loops', function (): void {
    test()->actingAsAdmin();
    Cache::flush();

    $page = Page::factory()->createOne();
    $chained = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();
    $looping = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();
    $healthy = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();
    $unchecked = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();

    foreach ([[$chained, true, false], [$looping, false, true], [$healthy, false, false]] as [$redirect, $chain, $loop]) {
        RedirectHealthSnapshot::query()->create([
            'page_url_id' => $redirect->getKey(),
            'source_url' => $redirect->url,
            'has_chain' => $chain,
            'has_loop' => $loop,
            'computed_at' => now(),
        ]);
    }

    $widget = Livewire::test(ListKitStatsWidget::class, ['resource' => RedirectResource::class])->assertSeeText('Needs attention');
    $instance = $widget->instance();
    assert($instance instanceof ListKitStatsWidget);
    $stats = (array) new ReflectionMethod($instance, 'getStats')->invoke($instance);

    expect(end($stats))->toBeInstanceOf(Stat::class)
        ->and(end($stats)->getValue())->toBe('2');

    Livewire::withQueryParams(redirectTileQuery(['health' => ['value' => 'needs_attention']]))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$chained, $looping])
        ->assertCanNotSeeTableRecords([$healthy, $unchecked]);
});

it('applies the matching filter for a saved link to a former tab', function (string $tab, string $expected): void {
    test()->actingAsAdmin();

    $page = Page::factory()->createOne();
    $records = [
        'active' => PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 4]),
        'inactive' => PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => false, 'hit_count' => 2]),
    ];
    $records['unused'] = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 0]);
    $visible = match ($expected) {
        'active' => [$records['active'], $records['unused']],
        'inactive' => [$records['inactive']],
        default => [$records['unused']],
    };

    Livewire::withQueryParams(['tab' => $tab])
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords($visible)
        ->assertCanNotSeeTableRecords(array_values(array_udiff($records, $visible, static fn (PageUrl $a, PageUrl $b): int => $a->getKey() <=> $b->getKey())));
})->with([
    'active' => ['active', 'active'],
    'inactive' => ['inactive', 'inactive'],
    'never used' => ['unused', 'unused'],
]);

it('shows the stats strip and hits chart above the list only while resource statistics are on', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ManageRedirects::class)
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->assertSeeLivewire(ListKitChartWidget::class);

    $settings = AdminSettings::instance();
    $settings->show_resource_statistics = false;
    $settings->save();

    Livewire::test(ManageRedirects::class)
        ->assertDontSeeLivewire(ListKitStatsWidget::class)
        ->assertDontSeeLivewire(ListKitChartWidget::class);
});

it('keeps the filters collapsed above the list until opened', function (): void {
    test()->actingAsAdmin();

    $component = Livewire::test(ManageRedirects::class)
        ->assertSeeHtml('x-show="areFiltersOpen"');

    $table = $component->instance()->getTable();

    expect($table->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible)
        ->and($table->getFiltersFormColumns())->toBe(4);
});

it('charts the last 30 days of redirect hits with empty days as zero', function (): void {
    test()->actingAsAdmin();
    Cache::flush();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));

    $redirect = PageUrl::factory()->redirect()->createOne();
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-12-08', 'hits' => 5]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-12-05', 'hits' => 4]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-10-20', 'hits' => 50]);

    $widget = Livewire::test(ListKitChartWidget::class, ['resource' => RedirectResource::class])
        ->assertSeeText('9 hits in the last 30 days.');
    $instance = $widget->instance();
    assert($instance instanceof ListKitChartWidget);
    $data = (array) new ReflectionMethod($instance, 'getData')->invoke($instance);
    $hits = $data['datasets'][0]['data'];

    expect($hits)->toHaveCount(30)
        ->and($hits[29])->toBe(5)
        ->and($hits[26])->toBe(4)
        ->and(array_sum($hits))->toBe(9);
});
