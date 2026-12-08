<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Fixtures\ListKit\ListKitFixtureResource;
use Capell\Core\Models\PageUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/** @return list<string> */
function listKitStatValues(ListKitStatsWidget $widget): array
{
    return array_values(array_map(
        static fn (Stat $stat): string => is_scalar($value = $stat->getValue()) ? (string) $value : '',
        (array) new ReflectionMethod($widget, 'getStats')->invoke($widget),
    ));
}

beforeEach(function (): void {
    Cache::flush();
    test()->actingAsAdmin();
    ListKitFixtureResource::$chartCalls = 0;
});

it('counts each declared tile from the list query and links it to its filter', function (): void {
    PageUrl::factory()->redirect()->count(2)->create(['status' => true]);

    $widget = Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertSeeText('Everything')
        ->assertDontSeeText('Switched off');

    expect(listKitStatValues($widget->instance()))->toBe(['2']);

    Cache::flush();
    PageUrl::factory()->redirect()->createOne(['status' => false]);

    Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertSeeText('Switched off')
        ->assertSeeHtml(e(ListKit::listUrl(ListKitFixtureResource::class, ['status' => ['value' => '0']])));
});

it('serves tile counts from the cache for 60 seconds', function (): void {
    PageUrl::factory()->redirect()->createOne(['status' => true]);
    $widget = Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class]);
    expect(listKitStatValues($widget->instance()))->toBe(['1']);

    PageUrl::factory()->redirect()->createOne(['status' => true]);
    expect(listKitStatValues(Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])->instance()))->toBe(['1']);

    $this->travel(61)->seconds();
    expect(listKitStatValues(Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])->instance()))->toBe(['2']);
});

it('renders nothing for a resource that does not declare the kit or that the actor cannot list', function (): void {
    PageUrl::factory()->redirect()->createOne();

    expect(listKitStatValues(Livewire::test(ListKitStatsWidget::class, ['resource' => PageUrl::class])->instance()))->toBe([]);

    test()->actingAs(test()->createUser());

    expect(listKitStatValues(Livewire::test(ListKitStatsWidget::class, ['resource' => ListKitFixtureResource::class])->instance()))->toBe([]);
});

it('draws the declared chart once per cache window', function (): void {
    PageUrl::factory()->redirect()->count(3)->create();

    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class])
        ->assertSeeText('Fixture chart')
        ->assertSeeText('Total 4');
    Livewire::test(ListKitChartWidget::class, ['resource' => ListKitFixtureResource::class]);

    expect(ListKitFixtureResource::$chartCalls)->toBe(1);
});

it('hides the tiles and chart while resource statistics are switched off', function (): void {
    expect(ListKitStatsWidget::canView())->toBeTrue()->and(ListKitChartWidget::canView())->toBeTrue();

    $settings = AdminSettings::instance();
    $settings->show_resource_statistics = false;
    $settings->save();

    expect(ListKitStatsWidget::canView())->toBeFalse()->and(ListKitChartWidget::canView())->toBeFalse()
        ->and(ListKit::headerWidgets(ListKitFixtureResource::class))->toHaveCount(2);
});

it('collapses filters above the list with the given form columns', function (): void {
    $table = ListKit::collapsibleFilters(Table::make(Livewire::test(ManageRedirects::class)->instance()), 3);

    expect($table->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible)
        ->and($table->getFiltersFormColumns())->toBe(3);
});

it('keeps one primary header action and puts the rest in one menu', function (): void {
    $primary = Action::make('create');
    $actions = ListKit::primaryWithOverflow($primary, [Action::make('export'), ActionGroup::make([Action::make('import')])]);
    $menu = $actions[1] ?? null;
    assert($menu instanceof ActionGroup);

    expect($actions)->toHaveCount(2)
        ->and($actions[0])->toBe($primary)
        ->and(array_map(fn (Action|ActionGroup $action): string => $action instanceof Action ? (string) $action->getName() : 'group', $menu->getActions()))->toBe(['export', 'group'])
        ->and(ListKit::primaryWithOverflow($primary, []))->toBe([$primary]);
});
