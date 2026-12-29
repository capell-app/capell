<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\SiteStatsDataProvider;
use Capell\Admin\Data\Dashboard\SiteStatsData;
use Capell\Admin\Data\PaletteCommandData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Capell\Admin\Livewire\GlobalCommandPalette;
use Capell\Admin\Livewire\InfoBanner;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

it('renders commands for local filtering and toggles or closes the global command palette', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAsUser();
    CapellAdmin::registerCommand(new PaletteCommandData(id: 'create', label: 'Create page', description: 'Add content', visible: static fn (Authenticatable $actor): bool => true));
    CapellAdmin::registerCommand(new PaletteCommandData(id: 'media', label: 'Media library', description: 'Find images', visible: static fn (Authenticatable $actor): bool => true));

    $palette = Livewire::test(GlobalCommandPalette::class);
    expect(array_column($palette->viewData('commands'), 'id'))->toBe(['create', 'media']);
    $palette->call('toggle')->assertSet('open', true)
        ->call('toggle')->assertSet('open', false)
        ->call('toggle')->assertSet('open', true)
        ->call('close')->assertSet('open', false);
    expect(array_column($palette->viewData('commands'), 'id'))->toBe(['create', 'media']);
});

it('hides info banners for dismissed hints and records new dismissals', function (): void {
    $user = test()->createUser();
    DB::table('users')
        ->where('id', $user->getKey())
        ->update(['dismissed_hints' => json_encode(['already-seen'])]);
    test()->actingAs($user);

    $dismissedBanner = new InfoBanner;
    $dismissedBanner->hintKey = 'already-seen';
    $dismissedBanner->mount();

    expect($dismissedBanner->visible)->toBeFalse();

    $visibleBanner = new InfoBanner;
    $visibleBanner->hintKey = 'new-hint';
    $visibleBanner->mount();
    $visibleBanner->dismiss();

    $dismissedHints = json_decode((string) DB::table('users')->where('id', $user->getKey())->value('dismissed_hints'), true);

    expect($visibleBanner->visible)->toBeFalse()
        ->and($dismissedHints)->toContain('already-seen')
        ->and($dismissedHints)->toContain('new-hint');
});

it('builds site stats from the configured provider and updates the dashboard period', function (): void {
    $provider = new class implements SiteStatsDataProvider
    {
        public function build(string $period): SiteStatsData
        {
            return new SiteStatsData(
                workQueueCount: 2,
                publishedCount: $period === 'last_30_days' ? 15 : 3,
                sparklinePublished: [1, 3, 5],
                pendingCount: 1,
                expiredCount: 0,
            );
        }
    };

    app()->instance(SiteStatsDataProvider::class, $provider);

    test()->actingAsAdmin();

    $page = domXPath(Livewire::test(SiteStatsOverviewFilamentWidget::class)
        ->dispatch('dashboardFilterChanged', period: 'last_30_days')
        ->html());
    $stats = collect(domElements($page, '//*[contains(concat(" ", @class, " "), " fi-wi-stats-overview-stat ")]'))
        ->mapWithKeys(static fn (DOMElement $stat): array => [
            trim(domText(domElement($page, './/*[@class="fi-wi-stats-overview-stat-label"]', $stat))) => trim(domText(domElement($page, './/*[@class="fi-wi-stats-overview-stat-value"]', $stat))),
        ])
        ->all();

    expect($stats)->toMatchArray([
        __('capell-admin::dashboard.stat_work_queue') => '2',
        __('capell-admin::dashboard.stat_published') => '15',
        __('capell-admin::dashboard.stat_scheduled') => '1',
        __('capell-admin::dashboard.stat_expired') => '0',
    ]);
});
