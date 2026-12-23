<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    // Publishing's child component currently resolves only live records.
    view()->getFinder()->prependNamespace('capell-admin', __DIR__ . '/../../Fixtures/views/restore');
    test()->actingAsAdmin();
});

it('says how many photos came back with what was restored', function (string $kind, Closure $restore): void {
    $owner = match ($kind) {
        'page' => Page::factory()->withTranslations()->createOne(),
        'layout' => Layout::factory()->createOne(),
        default => Site::factory()->withTranslations()->createOne(),
    };
    $photos = Media::factory()->model($owner)->count(2)->create();
    $owner instanceof Site ? DeleteSiteAction::run($owner) : $owner->delete();
    $photos->each(fn (Media $photo): ?bool => $photo->delete());

    $restore($owner);

    expect(Media::query()->whereKey($photos->modelKeys())->count())->toBe(2)
        ->and(FilamentNotificationSnapshots::pull()->map(fn (Notification $message): string => (string) $message->getBody())->implode(' '))->toContain('2 photos came back from the trash too.');
})->with([
    'a page, in its row' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($page))],
    'a page, in its editor' => ['page', fn (Page $page) => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('restore')],
    'a page, in the list' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->filterTable('trashed', false)->selectTableRecords([$page->id])->callAction(TestAction::make('restore')->table()->bulk())],
    'a layout, in its row' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($layout))],
    'a layout, in its editor' => ['layout', fn (Layout $layout) => Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->callAction('restore')],
    'a layout, in the list' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->filterTable('trashed', false)->selectTableRecords([$layout->id])->callAction(TestAction::make('restore')->table()->bulk())],
    'a site, in its editor' => ['site', fn (Site $site) => Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->callAction('restore')],
    'a site, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($site))],
    'sites, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->filterTable('trashed', false)->selectTableRecords([$site->id])->callAction(TestAction::make('restore')->table()->bulk())],
]);

it('says nothing about photos when none came back', function (): void {
    $page = Page::factory()->createOne();
    $page->delete();

    Livewire::test(ListPages::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($page));

    expect(FilamentNotificationSnapshots::pull()->map(fn (Notification $message): string => (string) $message->getBody())->all())->toBe(['']);
});
