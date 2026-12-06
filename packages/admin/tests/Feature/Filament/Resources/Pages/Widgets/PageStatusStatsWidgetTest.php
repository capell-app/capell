<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Pages\Widgets\PageStatusStatsWidget;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Cache::flush();
    test()->actingAsAdmin();
});

it('counts draft, scheduled and published pages and links each to the filtered list', function (): void {
    Page::factory()->count(2)->create(['visible_from' => PublishSentinel::draftValue()]);
    Page::factory()->createOne(['visible_from' => now()->addWeek()]);
    Page::factory()->count(3)->create(['visible_from' => now()->subDay()]);

    $published = Page::query()->published()->count();

    $widget = Livewire::test(PageStatusStatsWidget::class)
        ->assertSeeText(['Draft', 'Scheduled', 'Published'])
        ->assertSeeHtml('tableFilters%5Bpublish_status%5D%5Bvalue%5D=draft')
        ->assertSeeHtml('tableFilters%5Bpublish_status%5D%5Bvalue%5D=scheduled');

    $instance = $widget->instance();
    assert($instance instanceof PageStatusStatsWidget);

    $values = array_map(
        static fn (Stat $stat): string => is_scalar($value = $stat->getValue()) ? (string) $value : '',
        (array) new ReflectionMethod($instance, 'getStats')->invoke($instance),
    );

    expect($values)->toBe(['2', '1', (string) $published]);
});

it('shows the status stats above the Pages list', function (): void {
    Livewire::test(ListPages::class)
        ->assertSeeLivewire(PageStatusStatsWidget::class);
});
