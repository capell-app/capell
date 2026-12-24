<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Tests\Fixtures\Widgets\ReadsListStateWidget;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\RequestBroker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

/**
 * Sends one change on the list as a browser does: the list, and the widget above it that follows
 * the list, in the same request. Livewire::test() sends the list alone and never reaches the widget.
 *
 * @param  array<string, mixed>  $updates
 * @param  list<array{0: string, 1?: list<mixed>}>  $calls
 * @return string the words in the widget afterwards
 */
function widgetTextAfter(Testable $list, array $updates = [], array $calls = []): string
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $list->html(), $matches);
    $widget = collect($matches[1])
        ->map(static fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES))
        ->firstOrFail(static fn (string $snapshot): bool => in_array('tableColumnSearches', json_decode($snapshot, true)['memo']['props'] ?? [], true));

    $response = new RequestBroker(app())->temporarilyDisableExceptionHandlingAndMiddleware(
        static fn (RequestBroker $broker) => $broker->addHeaders(['X-Livewire' => true])->post(resolve('livewire')->getUpdateUri(), ['components' => [
            [
                'snapshot' => json_encode($list->snapshot, JSON_THROW_ON_ERROR),
                'updates' => $updates,
                'calls' => array_map(static fn (array $call): array => ['path' => '', 'method' => $call[0], 'params' => $call[1] ?? []], $calls),
            ],
            ['snapshot' => $widget, 'updates' => [], 'calls' => []],
        ]]),
    );

    resolve('livewire')->flushState();

    return strip_tags((string) $response->assertOk()->json('components.1.effects.html'));
}

it('keeps the Pages list working under a package widget that follows the list', function (): void {
    test()->actingAsAdmin();
    app()->tag([ReadsListStateWidget::class], PageResourceWidgetExtender::TAG);

    $harbour = Site::factory()->withTranslations()->createOne(['name' => 'Harbour']);
    $choir = Site::factory()->withTranslations()->createOne(['name' => 'Choir']);
    Page::factory()->site($harbour)->withTranslations()->createOne(['name' => 'Rope work']);
    Page::factory()->site($harbour)->withTranslations()->count(11)->create();
    Page::factory()->site($choir)->withTranslations()->count(2)->create();

    $list = Livewire::test(ListPages::class)->assertSuccessful()->assertSee('resource:PageResource');
    $filterToChoir = ['tableDeferredFilters.site_id.value' => (string) $choir->getKey()];

    expect(widgetTextAfter($list, ['tableSearch' => 'Rope']))->toContain('search:Rope', 'listed:1')
        ->and(widgetTextAfter($list, ['tableSort' => 'name:asc']))->toContain('sort:name:asc')
        ->and(widgetTextAfter($list, calls: [['gotoPage', [2, 'page']]]))->toContain('page:2')
        ->and(widgetTextAfter($list, ['activeTab' => (string) $choir->getKey()]))->toContain('tab:' . $choir->getKey(), 'listed:2')
        ->and(widgetTextAfter($list, $filterToChoir, [['applyTableFilters']]))->toContain('site:' . $choir->getKey(), 'listed:2');

    $filtered = Livewire::withQueryParams(['filters' => ['site_id' => ['value' => (string) $choir->getKey()]]])
        ->test(ListPages::class)
        ->assertSee('listed:2');

    expect(widgetTextAfter($filtered, calls: [['removeTableFilters']]))->toContain('listed:14');
});

it('keeps the panels of packages closed behind Figures, and the tiles of the list above it', function (): void {
    test()->actingAsAdmin();
    app()->tag([ReadsListStateWidget::class], PageResourceWidgetExtender::TAG);
    $figures = __('capell-admin::list_kit.figures');

    $html = Livewire::test(ListPages::class)->assertSuccessful()->html();

    expect($html)->toMatch('/ListKitStatsWidget.*?isCollapsed:\s+true.*?' . $figures . '.*?listed:/s');
});

it('shows no Figures when no package adds a panel', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListPages::class)->assertSuccessful()->assertDontSee(__('capell-admin::list_kit.figures'));
});
