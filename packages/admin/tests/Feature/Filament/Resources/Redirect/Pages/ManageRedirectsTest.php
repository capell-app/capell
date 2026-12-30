<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Fixtures\ListKit\RenderedListKitTiles;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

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
    Permission::findOrCreate('Delete:PageUrl', 'web');
    test()->actingAs(test()->createUserWithPermission([
        'ViewAny:PageUrl',
        'Import:PageUrl',
        'Export:PageUrl',
        'Delete:PageUrl',
    ]));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertActionVisible('importRedirects')
        ->assertActionVisible(ExportAction::class);
});

it('eager loads the target page while rendering automatic redirects', function (): void {
    test()->actingAsAdmin();

    // Lazy loading is only refused for models loaded together, so one redirect would prove nothing.
    $page = Page::factory()->createOne(['name' => 'Redirect target page']);
    $otherPage = Page::factory()->recycle($page->site)->createOne(['name' => 'Other target page']);

    $redirects = collect([$page, $otherPage])->map(
        fn (Page $target): PageUrl => PageUrl::factory()
            ->site($page->site)
            ->page($target)
            ->redirect()
            ->createOne(),
    );

    Model::preventLazyLoading();

    try {
        Livewire::test(ManageRedirects::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords($redirects);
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

    $site = Site::factory()->withTranslations()->createOne();

    $query = [
        'create_redirect' => true,
        'site_id' => 0,
        'language_id' => 0,
        'url' => '',
        'target_url' => '',
    ];

    test()->get(ManageRedirects::getUrl($query))->assertOk();

    // The form opens as it does without a query string: on the site it offers first.
    Livewire::withQueryParams($query)
        ->test(ManageRedirects::class)
        ->assertActionMounted(CreateAction::class)
        ->assertActionDataSet([
            'site_id' => $site->id,
            'url' => null,
            'target_url' => null,
        ]);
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

it('renders tile counts on the list page and each tile opens the list showing the rows it counted', function (): void {
    test()->actingAsAdmin();
    Cache::flush();
    Livewire::withoutLazyLoading();

    $page = Page::factory()->createOne();
    $active = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 4]);
    $inactive = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => false, 'hit_count' => 2]);
    $unused = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'hit_count' => 0]);
    PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne(['status' => true, 'deleted_at' => now()]);

    $html = Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertSeeText(__('capell-admin::button.more'))
        ->html();

    expect(RenderedListKitTiles::counts($html))->toBe([
        'All redirects' => '3',
        'Active' => '2',
        'Inactive' => '1',
        'Never used' => '1',
    ])
        ->and(RenderedListKitTiles::linkQuery($html, 'Inactive'))->toBe(['filters' => ['status' => ['value' => '0']]]);

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Inactive'))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$inactive])
        ->assertCanNotSeeTableRecords([$active, $unused]);

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Active'))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$active, $unused])
        ->assertCanNotSeeTableRecords([$inactive]);

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'Never used'))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$unused])
        ->assertCanNotSeeTableRecords([$active, $inactive]);

    Livewire::withQueryParams(RenderedListKitTiles::linkQuery($html, 'All redirects'))
        ->test(ManageRedirects::class)
        ->assertCanSeeTableRecords([$active, $inactive, $unused]);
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

it('renders no tiles or hits chart on the list while resource statistics are switched off', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    test()->actingAsAdmin();
    Livewire::withoutLazyLoading();
    PageUrl::factory()->redirect()->createOne();

    Livewire::test(ManageRedirects::class)
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->assertSeeLivewire(ListKitChartWidget::class)
        ->assertSeeText('All redirects');

    $settings = AdminSettings::instance();
    $settings->show_resource_statistics = false;
    $settings->save();

    $html = Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->assertDontSeeLivewire(ListKitStatsWidget::class)
        ->assertDontSeeLivewire(ListKitChartWidget::class)
        ->assertDontSeeText(__('capell-admin::redirects.hits_chart_heading'))
        ->html();

    expect(RenderedListKitTiles::counts($html))->toBe([]);
});

it('keeps the filters collapsed above the list until opened', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ManageRedirects::class)
        ->assertSeeHtml('x-show="areFiltersOpen"');
});

it('charts the last 30 days of redirect hits with empty days as zero, counting only the sites the actor may see', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    Permission::findOrCreate('ViewAny:PageUrl');
    Cache::flush();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));

    $redirect = PageUrl::factory()->redirect()->createOne();
    $otherSiteRedirect = PageUrl::factory()->redirect()->createOne();
    RedirectHitDay::query()->create(['page_url_id' => $otherSiteRedirect->getKey(), 'day' => '2026-12-08', 'hits' => 99]);
    RedirectHitDay::query()->create(['page_url_id' => $otherSiteRedirect->getKey(), 'day' => '2026-12-05', 'hits' => 77]);
    $viewer = test()->createUserWithPermission('ViewAny:PageUrl');
    // Assigned to the first redirect's site only, so the second site's hits must not be counted.
    $viewer->assignedSiteIds = collect([(int) $redirect->site_id]);

    test()->actingAs($viewer);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-12-08', 'hits' => 5]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-12-05', 'hits' => 4]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-10-20', 'hits' => 50]);

    $hits = array_fill(0, 30, 0);
    $hits[26] = 4;
    $hits[29] = 5;

    Livewire::withoutLazyLoading();

    Livewire::test(ManageRedirects::class)
        ->assertSeeLivewire(ListKitChartWidget::class)
        ->assertSeeText(__('capell-admin::redirects.hits_chart_heading'))
        ->assertSeeHtml(json_encode($hits, JSON_THROW_ON_ERROR));
});

it('saves the language opened from a redirect row', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne();
    $redirect = PageUrl::factory()->site($site)->manualRedirect()->createOne(['language_id' => $site->language_id]);

    Livewire::test(ManageRedirects::class)
        ->callTableAction('edit-language', $redirect, ['name' => 'Renamed language'])
        ->assertHasNoTableActionErrors();

    expect($site->language->refresh()->name)->toBe('Renamed language');
});

it('says whether a redirect leads to another redirect, and names the page it leads to', function (?bool $hasChain, string $words): void {
    test()->actingAsAdmin();

    $page = Page::factory()->createOne(['name' => 'Redirect target page']);
    $redirect = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();

    if ($hasChain !== null) {
        RedirectHealthSnapshot::query()->create([
            'page_url_id' => $redirect->id,
            'source_url' => '/old',
            'has_chain' => $hasChain,
            'has_loop' => false,
            'warning_count' => (int) $hasChain,
            'error_count' => 0,
        ]);
    }

    Livewire::test(ManageRedirects::class)
        ->assertTableColumnStateSet('chain_warning', __($words), record: $redirect)
        ->assertTableColumnHasDescription('target_url', 'Redirect target page', record: $redirect);
})->with([
    'a chain' => [true, 'capell-admin::table.chain_warning_detected'],
    'no chain' => [false, 'capell-admin::table.chain_warning_none'],
    'not checked yet' => [null, 'capell-admin::table.chain_warning_unknown'],
]);

it('names the page a redirect leads to only to somebody who may see that page', function (array $permissions, bool $isRestricted, bool $isNamed): void {
    $type = Blueprint::factory()->page()->createOne();

    if ($isRestricted) {
        $type->syncRoleRestrictions([(int) Role::findOrCreate('chefs', 'web')->getKey()]);
    }

    $page = Page::factory()->type($type)->createOne(['name' => 'Secret recipe']);
    $redirect = PageUrl::factory()->site($page->site)->page($page)->redirect()->createOne();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $viewer = test()->createUserWithPermission($permissions);
    $viewer->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($viewer);

    $list = Livewire::test(ManageRedirects::class)->assertCanSeeTableRecords([$redirect]);

    $isNamed ? $list->assertSee('Secret recipe') : $list->assertDontSee('Secret recipe');
})->with([
    'may see pages' => [['ViewAny:PageUrl', 'ViewAny:Page'], false, true],
    'may not see pages' => [['ViewAny:PageUrl'], false, false],
    'may see pages, but not this type' => [['ViewAny:PageUrl', 'ViewAny:Page'], true, false],
]);
