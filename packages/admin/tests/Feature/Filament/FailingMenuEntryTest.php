<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\MenuScreens;
use Capell\Admin\Tests\Fixtures\Search\FailingLedgerScreen;
use Capell\Admin\Tests\Fixtures\Search\FailingMenuItemsScreen;
use Capell\Admin\Tests\Fixtures\Search\FailingParentScreen;
use Capell\Admin\Tests\Fixtures\Search\PackageScreen;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;

uses(CreatesAdminUser::class);

/** The menu is on every admin screen, so an extension that breaks it would lock the owner out of Extensions too. */
beforeEach(function (): void {
    test()->actingAsAdmin();
    Exceptions::fake();
});

/** @param list<class-string<Page>|PageConfiguration> $screens */
function adminPanelWithScreens(array $screens): Panel
{
    $panel = expectPresent(Filament::getPanel('admin'));
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    Filament::setServingStatus();

    return $panel->pages($screens);
}

it('opens the admin and leaves out a menu entry that fails, for everybody, and reports it', function (string $failing, string $message): void {
    /** @var class-string<PackageScreen> $failing */
    adminPanelWithScreens([$failing, PackageScreen::class]);

    $this->get(PageResource::getUrl())
        ->assertOk()
        ->assertSee(PackageScreen::getUrl())
        ->assertDontSee($failing::getUrl());

    $reported = array_map(fn (Throwable $exception): string => $exception->getMessage(), Exceptions::reported());
    expect($reported)->not->toBeEmpty()->each->toContain($message);
})->with([
    'it asks about a package that is not there' => [FailingParentScreen::class, 'vendor/not-on-this-site'],
    'its access check fails' => [FailingLedgerScreen::class, 'Package screen failed'],
]);

it('leaves out only the menu items that fail when the menu asks them something', function (): void {
    adminPanelWithScreens([FailingMenuItemsScreen::class]);

    $this->get(PageResource::getUrl())
        ->assertOk()
        ->assertSee('/admin/working-item')
        ->assertDontSee('/admin/broken-');

    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the entry another extension put something under when that entry has no icon', function (): void {
    // Filament refuses to draw an entry with others under it and no icon, so the menu would fail for everybody.
    adminPanelWithScreens([PackageScreen::class])->navigationItems([
        NavigationItem::make('Placed under it')->key('placed-under')->url('/admin/placed-under')->parentItem(PackageScreen::class),
    ]);

    $this->get(PageResource::getUrl())
        ->assertOk()
        ->assertSee(PackageScreen::getUrl());
});

it('leaves the same entries out of the admin search', function (): void {
    $panel = adminPanelWithScreens([FailingParentScreen::class, FailingMenuItemsScreen::class, PackageScreen::class])->navigationItems([
        NavigationItem::make('Broken panel item')->url('/admin/broken-panel-item')->visible(fn (): never => throw new RuntimeException('Panel item failed')),
    ]);

    $found = array_map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()), resolve(MenuScreens::class)->all($panel));

    expect($found)->toContain('Package Screen', 'Working item')
        ->and($found)->not->toContain('Failing Parent Screen')
        // The search asks for no icon and no badge, so these still work there.
        ->and(array_values(array_filter($found, fn (string $label): bool => str_starts_with($label, 'Broken'))))->toBe(['Broken active', 'Broken badge', 'Broken icon']);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Panel item failed');
});

it('leaves out a screen that fails with its own configuration, and mixes up nothing for the screens after it', function (): void {
    $panel = adminPanelWithScreens([PageConfiguration::make(FailingParentScreen::class, 'second'), PackageScreen::class]);

    $keys = collect($panel->getNavigation())
        ->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
        ->map(fn (NavigationItem $item): string => $item->getKey());

    expect($keys)->toContain(PackageScreen::class, PageResource::class)
        ->and($keys)->not->toContain(FailingParentScreen::class)
        ->and(Filament::getCurrentPageConfigurationKey())->toBeNull()
        ->and(Filament::getCurrentResourceConfigurationKey())->toBeNull();

    Exceptions::assertReportedCount(1);
});
