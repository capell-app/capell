<?php

declare(strict_types=1);

use Capell\Admin\Data\PaletteCommandData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\GlobalSearch\CapellGlobalSearchProvider;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Tests\Fixtures\Autoload\ThrowingPackageSettingsPage;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Capell\Admin\Tests\Fixtures\Resources\FlatPageResource;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('global-search');

beforeEach(function (): void {
    test()->actingAsAdmin();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

it('finds a site by every globally searchable site attribute', function (): void {
    $siteNameToken = 'capell-admin-site-name-token';
    $siteTitleToken = 'capell-admin-site-title-token';

    $site = Site::factory()->createOne([
        'name' => $siteNameToken,
    ]);

    $site->translations()->create([
        'language_id' => $site->language_id,
        'title' => $siteTitleToken,
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());

    $resultsByName = $globalSearchProvider->getResults($siteNameToken);
    $resultsByTranslationTitle = $globalSearchProvider->getResults($siteTitleToken);

    $siteResultByName = $resultsByName?->getCategories()->get(SiteResource::getPluralModelLabel())?->first();
    $siteResultByTranslationTitle = $resultsByTranslationTitle?->getCategories()->get(SiteResource::getPluralModelLabel())?->first();

    expect($siteResultByName)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($siteResultByName->title)->toBe($site->name)
        ->and($siteResultByName->url)->toBe(SiteResource::getUrl('edit', ['record' => $site]))
        ->and($siteResultByTranslationTitle)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($siteResultByTranslationTitle->title)->toBe($site->name)
        ->and($siteResultByTranslationTitle->url)->toBe(SiteResource::getUrl('edit', ['record' => $site]));
});

it('finds a layout by every globally searchable layout attribute', function (): void {
    $layoutNameToken = 'capell-admin-layout-name-token';
    $layoutKeyToken = 'capell-admin-layout-key-token';

    $layout = Layout::factory()->createOne([
        'name' => $layoutNameToken,
        'key' => $layoutKeyToken,
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());

    $resultsByName = $globalSearchProvider->getResults($layoutNameToken);
    $resultsByKey = $globalSearchProvider->getResults($layoutKeyToken);

    $layoutResultByName = $resultsByName?->getCategories()->get(LayoutResource::getPluralModelLabel())?->first();
    $layoutResultByKey = $resultsByKey?->getCategories()->get(LayoutResource::getPluralModelLabel())?->first();

    expect($layoutResultByName)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($layoutResultByName->title)->toBe($layout->name)
        ->and($layoutResultByName->url)->toBe(LayoutResource::getUrl('edit', ['record' => $layout]))
        ->and($layoutResultByKey)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($layoutResultByKey->title)->toBe($layout->name)
        ->and($layoutResultByKey->url)->toBe(LayoutResource::getUrl('edit', ['record' => $layout]));
});

it('finds a page by every globally searchable page attribute', function (): void {
    $pageNameToken = 'capell-admin-page-name-token';
    $pageTitleToken = 'capell-admin-page-title-token';
    $pageSlugToken = 'capell-admin-page-slug-token';

    $page = Page::factory()
        ->withTranslations(data: [
            'title' => $pageTitleToken,
        ], slug: $pageSlugToken)
        ->createOne([
            'name' => $pageNameToken,
        ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());

    $resultsByName = $globalSearchProvider->getResults($pageNameToken);
    $resultsByTranslationTitle = $globalSearchProvider->getResults($pageTitleToken);
    $resultsBySlug = $globalSearchProvider->getResults($pageSlugToken);

    $pageResultByName = $resultsByName?->getCategories()->get(PageResource::getPluralModelLabel())?->first();
    $pageResultByTranslationTitle = $resultsByTranslationTitle?->getCategories()->get(PageResource::getPluralModelLabel())?->first();
    $pageResultBySlug = $resultsBySlug?->getCategories()->get(PageResource::getPluralModelLabel())?->first();

    expect($pageResultByName)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($pageResultByName->title)->toBe($page->name)
        ->and($pageResultByName->url)->toBe(PageResource::getUrl('edit', ['record' => $page]))
        ->and($pageResultByTranslationTitle)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($pageResultByTranslationTitle->title)->toBe($page->name)
        ->and($pageResultByTranslationTitle->url)->toBe(PageResource::getUrl('edit', ['record' => $page]))
        ->and($pageResultBySlug)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($pageResultBySlug->title)->toBe($page->name)
        ->and($pageResultBySlug->url)->toBe(PageResource::getUrl('edit', ['record' => $page]));
});

it('finds a blueprint by every globally searchable blueprint attribute', function (): void {
    $blueprintNameToken = 'capell-admin-blueprint-name-token';
    $blueprintKeyToken = 'capell-admin-blueprint-key-token';
    $blueprintNotesToken = 'capell-admin-blueprint-notes-token';
    $blueprintComponentToken = 'capell-admin-blueprint-component-token';

    $blueprint = Blueprint::factory()->createOne([
        'name' => $blueprintNameToken,
        'key' => $blueprintKeyToken,
        'admin' => [
            'configurator' => 'Default',
            'notes' => $blueprintNotesToken,
        ],
        'component' => $blueprintComponentToken,
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());

    $resultsByName = $globalSearchProvider->getResults($blueprintNameToken);
    $resultsByKey = $globalSearchProvider->getResults($blueprintKeyToken);
    $resultsByNotes = $globalSearchProvider->getResults($blueprintNotesToken);
    $resultsByComponent = $globalSearchProvider->getResults($blueprintComponentToken);

    $blueprintResultByName = $resultsByName?->getCategories()->get(BlueprintResource::getPluralModelLabel())?->first();
    $blueprintResultByKey = $resultsByKey?->getCategories()->get(BlueprintResource::getPluralModelLabel())?->first();
    $blueprintResultByNotes = $resultsByNotes?->getCategories()->get(BlueprintResource::getPluralModelLabel())?->first();
    $blueprintResultByComponent = $resultsByComponent?->getCategories()->get(BlueprintResource::getPluralModelLabel())?->first();
    $blueprintUrl = BlueprintResource::getGlobalSearchResultUrl($blueprint);

    expect($blueprintResultByName)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($blueprintResultByName->title)->toBe($blueprint->name)
        ->and($blueprintResultByName->url)->toBe($blueprintUrl)
        ->and($blueprintResultByKey)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($blueprintResultByKey->title)->toBe($blueprint->name)
        ->and($blueprintResultByKey->url)->toBe($blueprintUrl)
        ->and($blueprintResultByNotes)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($blueprintResultByNotes->title)->toBe($blueprint->name)
        ->and($blueprintResultByNotes->url)->toBe($blueprintUrl)
        ->and($blueprintResultByComponent)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($blueprintResultByComponent->title)->toBe($blueprint->name)
        ->and($blueprintResultByComponent->url)->toBe($blueprintUrl);
});

it('ranks a page name match before a translated title match', function (): void {
    $search = 'capell-admin-page-relevance-token';

    $nameMatch = Page::factory()->createOne(['name' => $search . ' name match']);
    Page::factory()
        ->withTranslations(data: ['title' => $search . ' translated title match'])
        ->createOne(['name' => 'Z page title match']);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());
    $result = $globalSearchProvider->getResults($search)?->getCategories()->get(PageResource::getPluralModelLabel())?->first();

    expect($result)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($result->title)->toBe($nameMatch->name);
});

it('ranks a site name match before a translated title match', function (): void {
    $search = 'capell-admin-site-relevance-token';

    $nameMatch = Site::factory()->createOne(['name' => $search . ' name match']);
    $titleMatch = Site::factory()->createOne(['name' => 'Z site title match']);
    $titleMatch->translations()->create([
        'language_id' => $titleMatch->language_id,
        'title' => $search . ' translated title match',
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());
    $result = $globalSearchProvider->getResults($search)?->getCategories()->get(SiteResource::getPluralModelLabel())?->first();

    expect($result)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($result->title)->toBe($nameMatch->name);
});

it('ranks a layout name match before a key match', function (): void {
    $search = 'capell-admin-layout-relevance-token';

    $nameMatch = Layout::factory()->createOne(['name' => $search . ' name match']);
    Layout::factory()->createOne([
        'name' => 'Z layout key match',
        'key' => $search . '-key-match',
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());
    $result = $globalSearchProvider->getResults($search)?->getCategories()->get(LayoutResource::getPluralModelLabel())?->first();

    expect($result)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($result->title)->toBe($nameMatch->name);
});

it('ranks a blueprint name match before a key match', function (): void {
    $search = 'capell-admin-blueprint-relevance-token';

    $nameMatch = Blueprint::factory()->createOne(['name' => $search . ' name match']);
    Blueprint::factory()->createOne([
        'name' => 'Z blueprint key match',
        'key' => $search . '-key-match',
    ]);

    $globalSearchProvider = expectPresent(Filament::getGlobalSearchProvider());
    $result = $globalSearchProvider->getResults($search)?->getCategories()->get(BlueprintResource::getPluralModelLabel())?->first();

    expect($result)
        ->toBeInstanceOf(GlobalSearchResult::class)
        ->and($result->title)->toBe($nameMatch->name);
});

it('escapes page breadcrumbs in global search details', function (): void {
    $site = Site::factory()->createOne(['default' => false, 'name' => 'Site <script>alert(1)</script>']);
    $parent = Page::factory()->site($site)->create(['name' => 'Parent <script>alert(2)</script>']);
    $page = Page::factory()->site($site)->parent($parent)->create(['name' => 'Child page']);

    $details = PageResource::getGlobalSearchResultDetails($page->load(['site', 'ancestors']));
    /** @var array<string, Htmlable|string|null> $details */
    $breadcrumb = collect($details)
        ->first(fn (mixed $detail): bool => $detail instanceof Htmlable);

    expect($breadcrumb)
        ->toBeInstanceOf(Htmlable::class);

    throw_unless($breadcrumb instanceof Htmlable, RuntimeException::class, 'Expected breadcrumb detail to be HTML.');

    expect($breadcrumb->toHtml())
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<script>alert(2)</script>')
        ->toContain('Site &lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('Parent &lt;script&gt;alert(2)&lt;/script&gt;');
});

it('shows a page result status as readable text, not badge markup', function (): void {
    // Catches: the status badge HTML rendered as a string, which Filament escapes and shows as code.
    Page::factory()->create(['name' => 'capell-admin-status-search']);

    Livewire::test(GlobalSearch::class)
        ->set('search', 'capell-admin-status-search')
        ->assertSee('capell-admin-status-search')
        ->assertDontSee('&lt;div', escape: false)
        ->assertDontSee('&lt;span', escape: false);

    $details = PageResource::getGlobalSearchResultDetails(Page::query()->where('name', 'capell-admin-status-search')->firstOrFail()->load(['site', 'ancestors']));
    $summary = collect($details)->last();

    expect($summary)->toBeString()
        ->and($summary)->not->toContain('<');
});

it('renders search results in the global search component', function (): void {
    Layout::factory()->createOne([
        'name' => 'capell-admin-component-search',
        'key' => 'capell-admin-component-search',
    ]);

    Livewire::test(GlobalSearch::class)
        ->set('search', 'capell-admin-component-search')
        ->assertSee('capell-admin-component-search');
});

/** @return array<string, string> result title => url, for one group of the admin search */
function adminSearchGroup(string $search, string $group): array
{
    $results = expectPresent(Filament::getGlobalSearchProvider())->getResults($search)?->getCategories()->get($group) ?? [];

    return collect($results)->mapWithKeys(fn (GlobalSearchResult $result): array => [$result->title instanceof Htmlable ? $result->title->toHtml() : $result->title => $result->url])->all();
}

it('finds a settings tab and opens the Settings screen on that tab', function (): void {
    // Catches: settings being missing from the search box, or a result that opens the wrong tab.
    expect(Filament::getGlobalSearchProvider())->toBeInstanceOf(CapellGlobalSearchProvider::class);

    $settings = adminSearchGroup('dashboard', 'Settings');

    expect($settings)->toHaveKey('Dashboard')
        ->and($settings['Dashboard'])->toBe(SettingsPage::getUrl(['tab' => 'dashboard']));

    Livewire::withQueryParams(['tab' => 'dashboard'])
        ->test(SettingsPage::class)
        ->assertOk()
        ->assertSeeHtml('data-tab-key="dashboard"');
});

it('lists every settings tab for "settings" and keeps the group short', function (): void {
    $settings = adminSearchGroup('settings', 'Settings');

    expect($settings)->toHaveKey('General')
        ->and($settings['General'])->toBe(SettingsPage::getUrl(['tab' => 'core']))
        ->and(count($settings))->toBeLessThanOrEqual(CapellGlobalSearchProvider::GROUP_LIMIT);
});

it('finds actions that open their form straight away', function (): void {
    // Catches: actions missing from the search box, or a link that lands on the list without opening the form.
    Site::factory()->createOne();
    // New page only offers itself once there is a page type to create.
    Blueprint::factory()->page()->default()->createOne();
    $newPage = adminSearchGroup('new page', 'Actions');
    $upload = adminSearchGroup('upload', 'Actions');
    $media = adminSearchGroup('images', 'Actions');

    expect($newPage)->toHaveKey('New page')
        ->and($newPage['New page'])->toBe(PageResource::getUrl('index', ['action' => 'create']))
        ->and($upload)->toHaveKey('Upload files')
        ->and($upload['Upload files'])->toBe(MediaResource::getUrl('index', ['action' => 'upload-files']))
        ->and($media)->toHaveKey('Upload files');

    // The browser asks the page to open the action named in the address once it has loaded.
    Livewire::withQueryParams(['action' => 'create'])->test(ListPages::class)
        ->assertSeeHtml('wire:init="mountDefaultActions"')
        ->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'create');
    Livewire::withQueryParams(['action' => 'upload-files'])->test(ListMedia::class)
        ->call('mountDefaultActions')
        ->assertSet('mountedActions.0.name', 'upload-files');
});

it('includes command palette entries registered by packages, once each', function (): void {
    CapellAdmin::registerCommand(new PaletteCommandData(id: 'acme.reports', label: 'Weekly acme figures', url: '/admin/acme-reports', visible: static fn (): bool => true));

    expect(adminSearchGroup('acme', 'Actions'))->toBe(['Weekly acme figures' => '/admin/acme-reports']);
});

it('never offers a setting or action the person cannot open', function (): void {
    // Catches: search leaking settings tabs or create actions to someone who may only view pages.
    Permission::findOrCreate('ViewAny:Page', 'web');
    test()->actingAs(test()->createUserWithPermission(['ViewAny:Page']));

    expect(adminSearchGroup('settings', 'Settings'))->toBe([])
        ->and(adminSearchGroup('general', 'Settings'))->toBe([])
        ->and(adminSearchGroup('new page', 'Actions'))->toBe([])
        ->and(adminSearchGroup('upload', 'Actions'))->toBe([])
        ->and(adminSearchGroup('invite', 'Actions'))->toBe([]);
});

it('offers no upload until there is a site to upload to', function (): void {
    expect(adminSearchGroup('upload', 'Actions'))->not->toHaveKey('Upload files');

    Site::factory()->createOne();

    expect(adminSearchGroup('upload', 'Actions'))->toHaveKey('Upload files');
});

it('shows settings and actions in the search box', function (): void {
    Livewire::test(GlobalSearch::class)
        ->set('search', 'new page')
        ->assertSee('Actions')
        ->assertSee('New page');
});

it('offers an invitation when the site has a default role to give, and never writes while searching', function (): void {
    // Catches: looking up who may be invited creating the default roles on every keystroke, and offering
    // an invitation that the Users list, which asks the same question, does not show.
    $roleClass = resolve(PermissionRegistrar::class)->getRoleClass();
    $presetRoles = array_map(fn (RolePreset $preset): string => $preset->roleName(), RolePreset::cases());
    $roleClass::query()->whereIn('name', $presetRoles)->delete();

    expect(adminSearchGroup('invite', 'Actions'))->not->toHaveKey('Invite someone')
        ->and($roleClass::query()->whereIn('name', $presetRoles)->count())->toBe(0);

    $roleClass::findOrCreate(RolePreset::Editor->roleName(), 'web');

    expect(adminSearchGroup('invite', 'Actions'))->toHaveKey('Invite someone')
        ->and($roleClass::query()->whereIn('name', $presetRoles)->count())->toBe(1);
});

it('drops a package settings page that fails instead of breaking the search box', function (): void {
    // Catches: one broken package settings page emptying the Settings group or failing the search box.
    expectPresent(Filament::getCurrentPanel())->pages([ThrowingPackageSettingsPage::class]);

    expect(adminSearchGroup('general', 'Settings'))->toHaveKey('General');

    Livewire::test(GlobalSearch::class)
        ->set('search', 'general')
        ->assertOk()
        ->assertSee('General');
});

it('finds a package page that has no parent or children, beside the ordinary pages', function (): void {
    // An event is one: the search asked it for its children and stopped with a server error for every search.
    $site = Site::factory()->createOne(['name' => 'Farm shop', 'default' => false]);
    $page = Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Harvest supper']);

    $found = FlatPageResource::getGlobalSearchEloquentQuery()->whereKey($page->getKey())->sole();
    assert($found instanceof FlatPage);
    $details = collect(FlatPageResource::getGlobalSearchResultDetails($found))
        ->map(fn (Htmlable|string $detail): string => $detail instanceof Htmlable ? $detail->toHtml() : $detail)
        ->implode(' ');

    expect($details)->toContain('Farm shop')
        ->and($details)->not->toContain('Child');
});

it('finds a page that is scheduled or has ended', function (array $dates): void {
    $site = Site::factory()->createOne(['name' => 'Farm shop']);
    Page::factory()->site($site)->withTranslations()->createOne(['name' => 'Harvest supper', ...$dates]);

    $results = expectPresent(Filament::getGlobalSearchProvider())->getResults('Harvest supper');

    expect(expectPresent($results)->getCategories()->flatten()->map(
        static fn (GlobalSearchResult $result): string => $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title,
    )->all())->toContain('Harvest supper');
})->with([
    'scheduled' => [fn (): array => ['visible_from' => now()->addMonth()]],
    'ended' => [fn (): array => ['visible_from' => now()->subMonths(2), 'visible_until' => now()->subMonth()]],
]);
