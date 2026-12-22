<?php

declare(strict_types=1);

use Acme\HostPanel\HostRotaPage;
use Acme\HostPanel\VendorOwnItemsPage;
use Acme\HostPanel\VendorToolsPage;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\Extensions\ExtensionPageNavigationItemBuilder;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\MenuScreens;
use Capell\Admin\Support\Navigation\WorkspaceNavigationManager;
use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Clusters\FixtureCluster;
use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Pages\FixtureClusteredPage;
use Capell\Admin\Tests\Fixtures\Search\PackageScreen;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(CreatesAdminUser::class);

/**
 * Installing a package must never take the site's own pages out of the menu. A page that does not declare its own
 * menu flag shares Filament's with every other such page, so hiding one has to leave that flag alone.
 */
beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return list<string> every link in the panel's sidebar, by name */
function menuLabels(Panel $panel): array
{
    // A new request builds its menu afresh.
    app()->forgetInstance(NavigationManager::class);
    Filament::setCurrentPanel($panel);

    return array_values(collect($panel->getNavigation())
        ->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
        ->flatMap(fn (NavigationItem $item): array => [$item, ...collect($item->getChildItems())->all()])
        ->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))
        ->all());
}

function bootedAdminPanel(): Panel
{
    $panel = expectPresent(Filament::getPanel('admin'));
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();

    return $panel;
}

it("keeps the app's own page in the menu when a package page is registered", function (bool $beforeBoot): void {
    $register = fn () => CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);

    if ($beforeBoot) {
        $register();
    }

    $panel = bootedAdminPanel()->pages([HostRotaPage::class, VendorToolsPage::class]);

    if (! $beforeBoot) {
        $register();
    }

    expect(menuLabels($panel))->toContain(HostRotaPage::LABEL)
        ->not->toContain('Vendor Tools Page')
        ->and(HostRotaPage::shouldRegisterNavigation())->toBeTrue();
})->with(['registered before the panel boots' => true, 'registered after the panel boots' => false]);

it('hides a package page registered after the menu was first asked for', function (): void {
    $panel = bootedAdminPanel()->pages([HostRotaPage::class, VendorToolsPage::class]);
    $manager = resolve(NavigationManager::class);
    CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);

    expect(resolve(NavigationManager::class))->toBe($manager)
        ->and(collect($panel->getNavigation())->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
            ->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))->all())
        ->toContain(HostRotaPage::LABEL)
        ->not->toContain('Vendor Tools Page');
});

it('hides a package page that has its own menu flag or writes its own menu items', function (): void {
    $panel = bootedAdminPanel()->pages([HostRotaPage::class, PackageScreen::class, VendorOwnItemsPage::class]);

    expect(menuLabels($panel))->toContain('Package Screen', 'Vendor Own Items Page');

    CapellAdmin::registerExtensionPage('vendor/tools', PackageScreen::class);
    CapellAdmin::registerExtensionPage('vendor/tools', VendorOwnItemsPage::class);

    expect(menuLabels($panel))->toContain(HostRotaPage::LABEL)
        ->not->toContain('Package Screen')
        ->not->toContain('Vendor Own Items Page');
});

it("lists the app's own page in the admin search and leaves the package page out", function (): void {
    CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);
    $panel = bootedAdminPanel()->pages([HostRotaPage::class, VendorToolsPage::class]);

    $found = array_map(
        fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()),
        resolve(MenuScreens::class)->all($panel),
    );

    expect($found)->toContain(HostRotaPage::LABEL)
        ->not->toContain('Vendor Tools Page');
});

it('keeps the package page on the Extensions screen', function (): void {
    CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);

    $labels = array_map(
        fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()),
        (new ExtensionPageNavigationItemBuilder)->items(),
    );

    expect($labels)->toContain('Vendor Tools Page');
});

it("hides only the package page when the panel's pages come from the component cache", function (): void {
    $cachePath = storage_path('framework/testing/extension-page-menu');
    config(['filament.cache_path' => $cachePath]);

    try {
        bootedAdminPanel()->pages([HostRotaPage::class, VendorToolsPage::class])->cacheComponents();

        $panel = bootedAdminPanel();
        new ReflectionProperty($panel, 'pages')->setValue($panel, []);
        $panel->restoreCachedComponents();
        CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);

        expect($panel->getPages())->toContain(HostRotaPage::class)
            ->toContain(VendorToolsPage::class)
            ->and(menuLabels($panel))->toContain(HostRotaPage::LABEL)
            ->not->toContain('Vendor Tools Page');
    } finally {
        File::deleteDirectory($cachePath);
    }
});

it("keeps each panel's own pages when an app has several panels", function (): void {
    CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);
    $admin = bootedAdminPanel()->pages([HostRotaPage::class, VendorToolsPage::class]);

    $secondCapell = Panel::make()->id('second')->path('second')->pages([HostRotaPage::class, VendorToolsPage::class]);
    new ReflectionProperty($secondCapell, 'plugins')->setValue($secondCapell, [CapellAdminPlugin::ID => CapellAdminPlugin::make()]);

    // A panel without Capell lists what its owner put on it, the package page included.
    $plain = Panel::make()->id('plain')->path('plain')->pages([HostRotaPage::class, VendorToolsPage::class]);

    expect(menuLabels($admin))->toContain(HostRotaPage::LABEL)->not->toContain('Vendor Tools Page')
        ->and(menuLabels($secondCapell))->toBe([HostRotaPage::LABEL])
        ->and(menuLabels($plain))->toBe([HostRotaPage::LABEL, 'Vendor Tools Page'])
        ->and(resolve(NavigationManager::class))->toBeInstanceOf(WorkspaceNavigationManager::class)
        ->and($admin->getPages())->toContain(VendorToolsPage::class);
});

it('leaves a registered cluster and its pages as they are', function (): void {
    Route::get('/admin/fixture-cluster', fn (): string => '')->name('filament.admin.fixture-cluster');
    Route::getRoutes()->refreshNameLookups();
    CapellAdmin::registerExtensionPage('vendor/clustered', FixtureCluster::class);
    CapellAdmin::registerExtensionPage('vendor/clustered', FixtureClusteredPage::class);
    $panel = bootedAdminPanel()->pages([FixtureCluster::class, FixtureClusteredPage::class]);

    expect(menuLabels($panel))->toContain(PlainLabel::from(FixtureCluster::getNavigationLabel()))
        ->and(FixtureClusteredPage::shouldRegisterNavigation())->toBeTrue();
});

it('never writes the menu flag that every page shares', function (): void {
    $flag = new ReflectionProperty(Page::class, 'shouldRegisterNavigation');

    foreach ([VendorToolsPage::class, PackageScreen::class, FixtureCluster::class] as $page) {
        CapellAdmin::registerExtensionPage('vendor/tools', $page);

        expect($flag->getValue())->toBeTrue($page . ' changed the flag every page shares');
    }
});

it('leaves out a package page added to the panel with its own configuration', function (): void {
    CapellAdmin::registerExtensionPage('vendor/tools', VendorToolsPage::class);
    $panel = bootedAdminPanel();
    new ReflectionProperty($panel, 'pageConfigurations')->setValue($panel, [
        HostRotaPage::class => ['default' => PageConfiguration::make(HostRotaPage::class, 'default')],
        VendorToolsPage::class => ['default' => PageConfiguration::make(VendorToolsPage::class, 'default')],
    ]);

    expect(menuLabels($panel))->toContain(HostRotaPage::LABEL)
        ->not->toContain('Vendor Tools Page');
});
