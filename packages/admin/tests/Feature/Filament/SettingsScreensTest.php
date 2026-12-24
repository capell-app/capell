<?php

declare(strict_types=1);

use Acme\HostPanel\HostRotaPage;
use Acme\HostPanel\VendorToolsPage;
use Capell\Admin\Actions\Navigation\BuildSettingsScreensAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Data\Navigation\SettingsHubEntryData;
use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\AdminNavigationOrganiser;
use Capell\Admin\Support\Navigation\MenuScreens;
use Capell\Admin\Tests\Fixtures\Navigation\VendorAskingForWebAddressesPage;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Site::factory()->createOne();
    test()->actingAsAdmin();
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
});

/**
 * Arranges these Website links as the sidebar does.
 *
 * @param  array<string, string>  $items  screen class or key => name
 * @return array{sidebar: array<string, list<string>>, settings: array<string, list<string>>}
 */
function arrangedWebsite(array $items): array
{
    [$groups, $listed] = resolve(AdminNavigationOrganiser::class)->arrange([NavigationGroup::make()->items(array_map(
        fn (string $key, string $label): NavigationItem => NavigationItem::make($label)->key($key)->group(NavigationGroupEnum::Website)->url('/admin/' . str($label)->slug()),
        array_keys($items),
        $items,
    ))]);
    $sidebar = [];
    $settings = [];

    foreach ($groups as $group) {
        $sidebar[(string) PlainLabel::from($group->getLabel() ?? '')] = array_values(collect($group->getItems())->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))->all());
    }

    foreach ($listed as [$section, $item]) {
        $settings[$section->getLabel()][] = PlainLabel::from($item->getLabel());
    }

    return ['sidebar' => $sidebar, 'settings' => $settings];
}

/** @param  list<string>  $permissions */
function signInHolding(array $permissions): void
{
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAs(test()->createUserWithPermission($permissions));
}

it("keeps six Website links, Capell's before those of an outside package, and lists the rest on the Settings screen", function (): void {
    $capell = [PageResource::class => 'Pages'];
    foreach (['Articles', 'Events', 'Knowledge base', 'Menus', 'News'] as $name) {
        $capell['Capell\\Example\\' . str($name)->studly()] = $name;
    }

    // Named so that it would come first in alphabetical order.
    $arranged = arrangedWebsite([VendorToolsPage::class => 'A tool from outside', ...$capell]);

    expect($arranged['sidebar']['Website'])->toBe(['Pages', 'Articles', 'Events', 'Knowledge base', 'Menus', 'News'])
        ->and($arranged['settings'])->toBe(['Content' => ['A tool from outside']]);

    // With room left it stays where its author put it.
    array_pop($capell);
    $arranged = arrangedWebsite([VendorToolsPage::class => 'A tool from outside', ...$capell]);

    expect($arranged['sidebar']['Website'])->toHaveCount(6)->toContain('A tool from outside')
        ->and($arranged['settings'])->toBe([]);
});

it("never moves or counts the site's own screens and links", function (): void {
    $items = [HostRotaPage::class => 'Staff rota', 'Shop front' => 'Shop front', PageResource::class => 'Pages'];
    foreach (['One', 'Two', 'Three', 'Four', 'Five', 'Six'] as $name) {
        $items['Capell\\Example\\' . $name] = $name;
    }

    $basePath = base_path();
    // The page's file now lies in the site itself, as app/Filament does.
    app()->setBasePath(dirname((string) new ReflectionClass(HostRotaPage::class)->getFileName(), 2));

    try {
        $arranged = arrangedWebsite($items);
    } finally {
        app()->setBasePath($basePath);
    }

    expect($arranged['sidebar']['Website'])->toHaveCount(8)->toContain('Staff rota', 'Shop front', 'Pages')
        ->and($arranged['settings'])->toBe(['Content' => ['Two']]);
});

it('lists a screen under the heading its package names, with what it is for, and finds it by its other words', function (): void {
    $panel = expectPresent(Filament::getCurrentPanel())->pages([VendorAskingForWebAddressesPage::class]);

    $entry = collect(BuildSettingsScreensAction::run())
        ->first(fn (SettingsHubGroupData $group): bool => $group->group->getLabel() === 'Web addresses')?->entries;

    expect(collect($entry)->first(fn (SettingsHubEntryData $entry): bool => $entry->label === 'Short links')?->description)->toBe('Short addresses for posters and leaflets')
        ->and(collect(resolve(MenuScreens::class)->all($panel))->map(fn (NavigationItem $item): string => $item->getKey()))->toContain(VendorAskingForWebAddressesPage::class);

    $found = expectPresent(Filament::getGlobalSearchProvider())->getResults('vanity')?->getCategories()->get('Screens') ?? [];
    expect(collect($found)->pluck('url')->all())->toBe([VendorAskingForWebAddressesPage::getNavigationUrl()]);
});

it('finds Charts and figures by its new name and by the one it had before', function (string $search): void {
    $found = expectPresent(Filament::getGlobalSearchProvider())->getResults($search)?->getCategories()->get('Screens') ?? [];

    expect(collect($found)->pluck('url')->all())->toContain(DashboardToolsPage::getUrl());
})->with(['charts and figures', 'dashboard tools']);

it('links one Redirects: the screen of the package that takes its place', function (): void {
    CapellAdmin::registerExtensionPage('vendor/tools', VendorAskingForWebAddressesPage::class);
    CapellAdmin::replaceNavigationItem(RedirectResource::class, VendorAskingForWebAddressesPage::class);
    expectPresent(Filament::getCurrentPanel())->pages([VendorAskingForWebAddressesPage::class]);

    $addresses = collect(BuildSettingsScreensAction::run())
        ->first(fn (SettingsHubGroupData $group): bool => $group->group->getLabel() === 'Web addresses')?->entries;

    expect(array_column($addresses ?? [], 'url'))->toBe([VendorAskingForWebAddressesPage::getNavigationUrl()]);
});

it('shows the list on Settings, each screen with a line saying what it is for', function (): void {
    foreach (BuildSettingsScreensAction::run() as $group) {
        foreach ($group->entries as $entry) {
            expect($entry->description)->not->toBeNull($entry->label . ' does not say what it is for');
        }
    }

    Livewire::test(SettingsPage::class)
        ->assertSeeInOrder(['Languages', 'Translations', 'See which pages still need translating', 'Running the site', 'Charts and figures'])
        ->assertSee(TranslationBoardPage::getUrl());
});

it('marks Settings in the menu while a screen it lists is open', function (string $screen): void {
    $html = get($screen::getUrl())->assertOk()->getContent();
    preg_match_all('/<li[^>]*class="[^"]*fi-sidebar-item[^"]*fi-active[^"]*".*?<\/li>/s', (string) $html, $active);

    expect($active[0])->toHaveCount(1)
        ->and($active[0][0])->toContain(SettingsPage::getUrl());
})->with([DashboardToolsPage::class, TranslationBoardPage::class, RedirectResource::class]);

it('gives someone without Settings the same list, with only their own screens', function (): void {
    signInHolding(['ViewAny:Page', 'ViewAny:PageUrl', 'Delete:PageUrl']);

    expect(SettingsPage::canAccess())->toBeFalse();

    Livewire::test(SettingsListPage::class)->assertOk()
        ->assertSee(RedirectResource::getUrl())
        ->assertSee('Send visitors from an old address to a new one')
        ->assertDontSee(TranslationBoardPage::getUrl())
        ->assertDontSee(DashboardToolsPage::getUrl());
});

it('refuses the list to someone with nothing on it, and never asks for a permission for it', function (): void {
    SyncCapellPermissionsAction::run();

    expect(Permission::query()->where('name', 'like', '%:SettingsListPage')->count())->toBe(0)
        ->and(config('filament-shield.pages.exclude'))->toContain(SettingsListPage::class);

    signInHolding(['ViewAny:Page']);
    Livewire::test(SettingsListPage::class)->assertForbidden();
});

it("leaves a menu of the owner's own making as it is", function (): void {
    $panel = expectPresent(Filament::getCurrentPanel());
    $panel->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder->items([
        NavigationItem::make('Redirects')->key(RedirectResource::class)->url('/admin/redirects'),
    ]));

    expect(resolve(MenuScreens::class)->onSettingsScreen($panel))->toBe([])
        ->and(arrangedWebsite([RedirectResource::class => 'Redirects'])['sidebar'])->toBe(['Website' => ['Redirects']]);
});
