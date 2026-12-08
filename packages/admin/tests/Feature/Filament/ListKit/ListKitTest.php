<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Fixtures\ListKit\ListKitFixturePage;
use Capell\Admin\Tests\Fixtures\ListKit\ListKitFixtureResource;
use Capell\Core\Models\PageUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * The tiles as rendered: label => value, in page order.
 *
 * @return array<string, string>
 */
function renderedListKitTiles(Testable $widget): array
{
    preg_match_all(
        '/fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $widget->html(),
        $matches,
    );

    return array_combine($matches[1], $matches[2]);
}

function renderListKitTiles(): Testable
{
    return Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class]);
}

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
    ListKitFixtureResource::$chartCalls = 0;
});

it('renders the tiles, chart, collapsed filters and one header menu on a list that adopts the kit', function (): void {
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

    expect(renderedListKitTiles($widget))->toBe(['Everything' => '3', 'Switched off' => '1']);
});

it('serves tile counts from the cache for 60 seconds', function (): void {
    PageUrl::factory()->redirect()->createOne(['status' => true]);
    expect(renderedListKitTiles(renderListKitTiles()))->toBe(['Everything' => '1', 'Switched off' => '0']);

    PageUrl::factory()->redirect()->count(6)->create(['status' => true]);
    expect(renderedListKitTiles(renderListKitTiles()))->toBe(['Everything' => '1', 'Switched off' => '0']);

    $this->travel(61)->seconds();
    expect(renderedListKitTiles(renderListKitTiles()))->toBe(['Everything' => '7', 'Switched off' => '0']);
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
    PageUrl::factory()->redirect()->count(3)->create();

    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertSeeText('Fixture chart');
    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class]);

    expect(ListKitFixtureResource::$chartCalls)->toBe(1);
});
