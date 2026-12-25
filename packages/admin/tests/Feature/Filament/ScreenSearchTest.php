<?php

declare(strict_types=1);

use Capell\Admin\Actions\Navigation\BuildSettingsScreensAction;
use Capell\Admin\Actions\Search\BuildScreenSearchEntriesAction;
use Capell\Admin\Data\Navigation\SettingsHubEntryData;
use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Filament\Resources\InboundWebhookEvents\InboundWebhookEventResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\MenuScreens;
use Capell\Admin\Tests\Fixtures\Metrics\SiteAdminMetricsTestCollector;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Fixtures\Search\BarnStoriesResource;
use Capell\Admin\Tests\Fixtures\Search\ClusteredLedgerScreen;
use Capell\Admin\Tests\Fixtures\Search\DeveloperLedgerScreen;
use Capell\Admin\Tests\Fixtures\Search\FailingLedgerScreen;
use Capell\Admin\Tests\Fixtures\Search\FarmOrdersScreen;
use Capell\Admin\Tests\Fixtures\Search\ForbiddenLedgerScreen;
use Capell\Admin\Tests\Fixtures\Search\OwnMenuItemsScreen;
use Capell\Admin\Tests\Fixtures\Search\PackagePagesResource;
use Capell\Admin\Tests\Fixtures\Search\PackageScreen;
use Capell\Admin\Tests\Fixtures\Search\UnlistedLedgerScreen;
use Capell\Admin\Tests\Support\SiteScopedUserFactory;
use Capell\Admin\Tests\Support\StoredWebhookEvent;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('global-search');

beforeEach(function (): void {
    // Both screens are in the menu only once they have something to show.
    StoredWebhookEvent::create();
    resolve(MetricCollectorRegistry::class)->register(SiteAdminMetricsTestCollector::class);

    test()->actingAsAdmin();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

/** @return array<string, string> screen name => address, as the search box lists them */
function screensFoundFor(string $search): array
{
    $results = expectPresent(Filament::getGlobalSearchProvider())->getResults($search)?->getCategories()->get('Screens') ?? [];

    return collect($results)->mapWithKeys(fn (GlobalSearchResult $result): array => [PlainLabel::from($result->title) => $result->url])->all();
}

/** @return array<string, string> every screen the search can list for this person, by name */
function searchableScreens(): array
{
    return collect(BuildScreenSearchEntriesAction::run())
        ->mapWithKeys(fn (AdminSearchEntryData $entry): array => [$entry->label => $entry->url])
        ->all();
}

/** @return array<string, string> every link in the sidebar's groups, by name */
function sidebarScreens(): array
{
    return collect(Filament::getNavigation())
        ->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
        ->flatMap(fn (NavigationItem $item): array => [$item, ...collect($item->getChildItems())->all()])
        ->mapWithKeys(fn (NavigationItem $item): array => [PlainLabel::from($item->getLabel()) => (string) $item->getUrl()])
        ->all();
}

/** @return array<string, string> every link in the list on the Settings screen, by name */
function listedScreens(): array
{
    return collect(BuildSettingsScreensAction::run())
        ->flatMap(fn (SettingsHubGroupData $group): array => $group->entries)
        ->mapWithKeys(fn (SettingsHubEntryData $entry): array => [$entry->label => $entry->url])
        ->all();
}

/**
 * What the search box sends to the browser for a search, in every group: each result's name and address.
 *
 * @return array{names: list<string>, addresses: list<string>}
 */
function searchBoxShows(string $search): array
{
    $html = Livewire::test(GlobalSearch::class)->set('search', $search)->assertOk()->html();
    preg_match_all('/<h4[^>]*>(.*?)<\/h4>/s', $html, $names);
    preg_match_all('/href="([^"]*)"/', $html, $addresses);

    return [
        'names' => array_map(fn (string $name): string => trim(html_entity_decode($name)), $names[1]),
        'addresses' => array_map(html_entity_decode(...), $addresses[1]),
    ];
}

/** @param  list<string>  $permissions */
function actAsPersonWith(array $permissions): void
{
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAs(test()->createUserWithPermission($permissions));
}

it('finds a sidebar screen by its own name', function (string $search, string $screen): void {
    expect(screensFoundFor($search))->toContain($screen::getUrl());
})->with([
    ['redirects', RedirectResource::class],
    ['translations', TranslationBoardPage::class],
    ['site health', SiteHealthPage::class],
    ['activity', ActivityResource::class],
]);

it('finds a Core screen by everyday words and says what it is for', function (): void {
    expect(screensFoundFor('old address'))->toBe(['Redirects' => RedirectResource::getUrl()])
        ->and(array_keys(screensFoundFor('trash')))->toEqualCanonicalizing(['Pages', 'Media', 'Layouts', 'Sites'])
        ->and(screensFoundFor('who changed'))->toBe(['Activity Log' => ActivityResource::getUrl()]);

    Livewire::test(GlobalSearch::class)
        ->set('search', 'old address')
        ->assertSee('Screens')
        ->assertSee('Send visitors from an old address to a new one');
});

it('finds Themes by the American spelling as well', function (string $search): void {
    expect(screensFoundFor($search))->toHaveKey('Themes');
})->with(['colour', 'color', 'colors']);

it('names the field of a record result when a screen matches too', function (): void {
    Layout::factory()->createOne(['name' => 'Layouts for barns', 'site_id' => Site::factory()->createOne(['name' => 'Barn & sites'])->getKey()]);

    Livewire::test(GlobalSearch::class)
        ->set('search', 'layouts')
        ->assertSee('Screens')
        ->assertSeeText('Site: Barn & sites');
});

it('has everyday words for every admin screen in the menu', function (): void {
    // Catches: a screen added to the menu without words, and a language key that is missing.
    $inMenu = collect(resolve(MenuScreens::class)->all(expectPresent(Filament::getCurrentPanel())))
        ->map(fn (NavigationItem $item): string => $item->getKey())
        ->filter(fn (string $key): bool => str_starts_with($key, 'Capell\\Admin\\Filament\\'));

    expect($inMenu->diff(array_keys(BuildScreenSearchEntriesAction::SCREEN_TEXT))->values()->all())->toBe([])
        ->and($inMenu->count())->toBeGreaterThan(10);

    foreach (BuildScreenSearchEntriesAction::SCREEN_TEXT as [$about, $words]) {
        expect(Lang::has($about))->toBeTrue($about)->and(Lang::has($words))->toBeTrue($words);
    }
});

it('lists the same screens as the sidebar and the Settings screen', function (string $role): void {
    // Catches: search and sidebar drifting apart, in either direction, for any kind of person.
    match ($role) {
        'super admin' => $this->actingAsAdmin(),
        'developer' => $this->actingAsDeveloper(),
        'site owner' => actAsPersonWith(['ViewAny:Site', 'ViewAny:Language', 'View:SiteHealthPage']),
        'editor' => actAsPersonWith(['ViewAny:Page', 'ViewAny:Media', 'ViewAny:PageUrl', 'Update:PageUrl']),
        default => actAsPersonWith([]),
    };

    expect(searchableScreens())->toEqualCanonicalizing([...sidebarScreens(), ...listedScreens()])
        ->and(array_keys(searchableScreens()))->toEqualCanonicalizing(array_keys([...sidebarScreens(), ...listedScreens()]));
})->with(['super admin', 'developer', 'site owner', 'editor', 'no permissions']);

it('never names a screen, or gives its address, to someone with a limited role who may not open it', function (string $search, string $name, string $screen): void {
    // The first look, as an administrator, shows that the words do find the screen.
    $administrator = searchBoxShows($search);
    expect($administrator['names'])->toContain($name)
        ->and($administrator['addresses'])->toContain($screen::getUrl());

    actAsPersonWith(['ViewAny:Page']);

    $person = searchBoxShows($search);
    expect($person['names'])->not->toContain($name)
        ->and($person['addresses'])->not->toContain($screen::getUrl())
        ->and(searchableScreens())->not->toHaveKey($name)->not->toContain($screen::getUrl())
        ->toContain(PageResource::getUrl());
})->with([
    ['redirects', 'Redirects', RedirectResource::class],
    ['old address', 'Redirects', RedirectResource::class],
    ['users', 'Users', UserResource::class],
    ['activity', 'Activity Log', ActivityResource::class],
    ['settings', 'Settings', SettingsPage::class],
    ['site health', 'Site health', SiteHealthPage::class],
    ['webhook', 'Webhook events', InboundWebhookEventResource::class],
]);

it('shows each default role only its own screens, whichever screen it searches for', function (RoleTemplate $role, array $never): void {
    $everyScreen = searchableScreens();

    foreach ($everyScreen as $name => $address) {
        expect(searchBoxShows($name)['addresses'])->toContain($address);
    }

    actAsPersonWith(resolve(RoleTemplatePermissions::class)->permissionsFor($role));

    $allowed = [...array_values(sidebarScreens()), ...array_values(listedScreens())];
    $refused = array_diff($everyScreen, $allowed);

    // Named here as well, so the test does not rest on the sidebar alone.
    expect(array_keys($refused))->toContain(...$never);

    foreach ($refused as $name => $address) {
        $shown = searchBoxShows($name);
        expect($shown['addresses'])->not->toContain($address);

        // An administrator has a Settings link too: the list of their own screens, at its own address.
        if (! array_key_exists($name, searchableScreens())) {
            expect($shown['names'])->not->toContain($name);
        }
    }
})->with([
    'Author' => [RoleTemplate::Author, ['Redirects', 'Users', 'Roles', 'Settings', 'Sites', 'Extensions', 'Webhook events']],
    'Editor' => [RoleTemplate::Editor, ['Users', 'Roles', 'Settings', 'Sites', 'Extensions', 'Webhook events']],
    'Administrator' => [RoleTemplate::Administrator, ['Extensions', 'Webhook events']],
]);

it('lists nothing for someone who is not signed in', function (): void {
    auth()->logout();

    expect(BuildScreenSearchEntriesAction::run())->toBe([]);
});

it('checks a site-limited person in the site they are working in', function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();

    $shop = Site::factory()->createOne();
    $blog = Site::factory()->createOne();
    $person = SiteScopedUserFactory::create($shop, ['ViewAny:Page', 'View:SiteHealthPage']);
    PermissionTeamContext::run($blog->getKey(), function () use ($person, $blog): void {
        Role::findOrCreate('blog-writer', 'web');
        $person->assignRoleForSite($blog, 'blog-writer');
        $person->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'));
    }, $person);
    $this->actingAs($person);

    $screensIn = function (Site $site): array {
        app()->forgetScopedInstances();
        request()->setLaravelSession(session()->driver());
        request()->setUserResolver(fn () => auth()->user());

        session()->put('capell.current_site_id', $site->getKey());

        return [...searchableScreens(), ...searchBoxShows('site health')['addresses']];
    };

    expect($screensIn($shop))->toContain(PageResource::getUrl())->toContain(SiteHealthPage::getUrl())
        ->and($screensIn($blog))->toContain(PageResource::getUrl())
        ->not->toHaveKey('Site health')->not->toContain(SiteHealthPage::getUrl())
        ->not->toHaveKey('Redirects')->not->toHaveKey('Settings');
});

it('covers a package screen because it is in the menu, and never one that is hidden', function (): void {
    expectPresent(Filament::getCurrentPanel())->pages([
        PackageScreen::class,
        ForbiddenLedgerScreen::class,
        UnlistedLedgerScreen::class,
        FailingLedgerScreen::class,
        DeveloperLedgerScreen::class,
        OwnMenuItemsScreen::class,
        ClusteredLedgerScreen::class,
    ]);
    actAsPersonWith(['ViewAny:Page']);

    expect(screensFoundFor('package screen'))->toBe(['Package Screen' => PackageScreen::getUrl()])
        ->and(screensFoundFor('bookings'))->toBe(['Barn bookings' => '/admin/barn-bookings']);

    expect(searchBoxShows('ledger'))->toBe(['names' => [], 'addresses' => []]);

    expect(implode(' ', [...array_keys(searchableScreens()), ...searchableScreens()]))->not->toContain('edger');
});

/*
 * Bug caught: a screen that an extension registers is out of the menu on purpose, and the search listed the menu only, so
 * somebody who had just added an extension could not find it by its name.
 */
it('finds the screens of extensions, for those who may open them', function (): void {
    expectPresent(Filament::getCurrentPanel())->pages([PackageScreen::class, ForbiddenLedgerScreen::class, FailingLedgerScreen::class, UnlistedLedgerScreen::class]);
    CapellAdmin::registerExtensionPage('vendor/ledger', PackageScreen::class);
    CapellAdmin::registerExtensionPage('vendor/ledger', ForbiddenLedgerScreen::class);
    CapellAdmin::registerExtensionPage('vendor/ledger', FailingLedgerScreen::class);
    actAsPersonWith(['ViewAny:Page']);

    expect(sidebarScreens())->not->toHaveKey('Package Screen')
        ->and(screensFoundFor('package screen'))->toBe(['Package Screen' => PackageScreen::getUrl()])
        ->and(implode(' ', [...array_keys(searchableScreens()), ...searchableScreens()]))->not->toContain('edger');
});

it("shows the site's own group in the menu and finds its screens by name", function (): void {
    expectPresent(Filament::getCurrentPanel())->navigationItems([
        NavigationItem::make('Boats')->group('Boat hire')->url('/admin/boats'),
        NavigationItem::make('Skippers')->group('Boat hire')->url('/admin/skippers'),
    ]);
    $menu = collect(Filament::getNavigation())->mapWithKeys(fn (NavigationGroup $group): array => [
        (string) PlainLabel::from($group->getLabel()) => collect($group->getItems())->map(fn (NavigationItem $item): string => PlainLabel::from($item->getLabel()))->values()->all(),
    ]);

    expect($menu->keys()->last())->toBe('Boat hire')
        ->and($menu->last())->toBe(['Boats', 'Skippers'])
        ->and($menu['Settings'])->toBe(['Settings', 'Sites', 'Users', 'Extensions', 'Site health'])
        ->and(screensFoundFor('skippers'))->toBe(['Skippers' => '/admin/skippers']);
});

it("marks the site's own groups for the script that closes new ones in a browser with an older list", function (): void {
    expectPresent(Filament::getCurrentPanel())->navigationItems([NavigationItem::make('Boats')->group('Boat hire')->url('/admin/boats')]);

    $html = (string) get(UserResource::getUrl())->assertOk()->getContent();

    expect(preg_match_all('/<li[^>]*data-group-label="([^"]*)"[^>]*data-capell-own-group/s', $html, $marked))->toBe(1)
        ->and($marked[1])->toBe(['Boat hire'])
        // After Filament's own script, which writes the list in a browser that has none.
        ->and(strpos($html, 'capell:sidebar:seen_groups'))->toBeGreaterThan((int) strpos($html, "'filament:sidebar:collapsed_groups',"));
});

it("finds a package screen that takes a Core screen's place by the same everyday words", function (): void {
    expectPresent(Filament::getCurrentPanel())->pages([PackageScreen::class]);
    CapellAdmin::replaceNavigationItem(RedirectResource::class, PackageScreen::class);

    expect(screensFoundFor('old address'))->toBe(['Package Screen' => PackageScreen::getUrl()]);
});

it("gives Core's words to a package's version of the same screen, not to a screen built on it", function (): void {
    // Catches: Articles, which is built on Pages, being described as Pages.
    expectPresent(Filament::getCurrentPanel())->resources([PackagePagesResource::class, BarnStoriesResource::class]);

    $about = collect(BuildScreenSearchEntriesAction::run())->mapWithKeys(fn (AdminSearchEntryData $entry): array => [$entry->url => $entry->about]);

    expect($about['/admin/package-pages'])->toBe($about[PageResource::getUrl()])->not->toBeNull()
        ->and($about['/admin/barn-stories'])->toBeNull();
});

it('lists a screen once, in place of the fixed "Go to" command for it', function (): void {
    $categories = expectPresent(expectPresent(Filament::getGlobalSearchProvider())->getResults('themes'))->getCategories();
    $links = $categories->flatten()->map(fn (GlobalSearchResult $result): string => $result->url);

    expect($categories->keys()->first())->toBe('Screens')
        ->and($links->filter(fn (string $url): bool => $url === ThemeResource::getUrl())->count())->toBe(1);
});

it('shows screens before the pages that match', function (): void {
    Page::factory()->createOne(['name' => 'Redirects for beginners']);
    $groups = expectPresent(expectPresent(Filament::getGlobalSearchProvider())->getResults('redirects'))->getCategories()->keys()->all();

    expect(array_slice($groups, 0, 2))->toBe(['Screens', PageResource::getPluralModelLabel()]);
});

it('runs no extra query for each screen in the menu', function (): void {
    // Catches: search building the sidebar, which works out every badge, on each search.
    $queries = function (): array {
        BuildScreenSearchEntriesAction::run();
        DB::flushQueryLog();
        DB::enableQueryLog();
        BuildScreenSearchEntriesAction::run();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $before = $queries();
    expectPresent(Filament::getCurrentPanel())->pages([PackageScreen::class, FarmOrdersScreen::class]);
    $after = $queries();

    expect(searchableScreens())->toHaveKeys(['Package Screen', 'Farm Orders Screen'])
        ->and($after)->toBe($before);
});
