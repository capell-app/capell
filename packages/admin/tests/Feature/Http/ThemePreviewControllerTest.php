<?php

declare(strict_types=1);

use Capell\Admin\Actions\Themes\CreateThemePreviewUrlAction;
use Capell\Admin\Actions\Themes\DressThemePreviewAction;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Core\ThemeStudio\Preview\ThemePreviewSigner;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Response;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * @return array{0: Theme, 1: Site, 2: Page}
 */
function createThemePreviewTestRecords(): array
{
    $activeTheme = Theme::withoutEvents(fn (): Theme => Theme::factory()->defaultMeta()->create([
        'key' => 'active-preview-test',
        'meta' => [
            'colors' => [
                'primary' => '1, 2, 3',
                'secondary' => '4, 5, 6',
            ],
        ],
    ]));
    $previewTheme = Theme::withoutEvents(fn (): Theme => Theme::factory()->defaultMeta()->create([
        'key' => 'preview-theme-test-' . getmypid() . '-' . bin2hex(random_bytes(4)),
        'meta' => [
            'colors' => [
                'primary' => '12, 34, 56',
                'secondary' => '65, 43, 21',
            ],
        ],
    ]));
    $site = Site::factory()->theme($activeTheme)->withTranslations()->create();
    $layout = Layout::factory()->default()->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->home()
        ->withTranslations(
            languages: $site->language,
            data: ['content' => '<p>Preview page content</p>'],
            slug: '/',
            contentStructure: ContentStructure::Html,
        )
        ->create();

    createPreviewThemeOverride($previewTheme);

    return [$previewTheme, $site, $page];
}

/**
 * Theme override roots written by this file; each test removes them so no worker leaves files for another.
 *
 * @return list<string>
 */
function pullThemePreviewOverrideRoots(?string $root = null): array
{
    static $roots = [];

    if ($root !== null) {
        $roots[] = $root;

        return $roots;
    }

    $pulled = $roots;
    $roots = [];

    return $pulled;
}

function createPreviewThemeOverride(Theme $theme): void
{
    pullThemePreviewOverrideRoots(resource_path('themes/' . $theme->key));
    $viewDirectory = resource_path('themes/' . $theme->key . '/livewire/page');

    if (! is_dir($viewDirectory)) {
        mkdir($viewDirectory, 0755, true);
    }

    file_put_contents($viewDirectory . '/page.blade.php', '<div>Preview theme override rendered</div>');
}

/** @param SupportCollection<int, int> $assignedSiteIds */
function createThemePreviewPanelUser(bool $canAccessPanel, SupportCollection $assignedSiteIds): Authenticatable
{
    $user = new class($canAccessPanel, $assignedSiteIds) extends Authenticatable implements FilamentUser
    {
        /** @use HasFactory<Factory<self>> */
        use HasFactory;

        /** @var SupportCollection<int, int> */
        public SupportCollection $assignedSiteIds;

        protected $table = 'users';

        /**
         * @param  SupportCollection<int, int>  $assignedSiteIds
         */
        public function __construct(
            public bool $panelAccess = false,
            ?SupportCollection $assignedSiteIds = null,
        ) {
            parent::__construct();
            $this->assignedSiteIds = $assignedSiteIds ?? collect();
        }

        public function canAccessPanel(Panel $panel): bool
        {
            return $this->panelAccess;
        }

        public function hasRole(mixed ...$roles): bool
        {
            return false;
        }

        public function isGlobalAdmin(): bool
        {
            return false;
        }

        /**
         * @return SupportCollection<int, int>
         */
        public function getAssignedSiteIds(): SupportCollection
        {
            return $this->assignedSiteIds;
        }
    };

    $user->forceFill([
        'name' => 'Theme Preview User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);

    return $user;
}

beforeEach(function (): void {
    // The preview renders the full public page, which resolves the published frontend manifest. Provide it here
    // rather than relying on another test in the same worker having left one in the shared public path.
    $manifestPath = public_path('vendor/capell-frontend/manifest.json');

    if (! File::exists($manifestPath)) {
        File::ensureDirectoryExists(dirname($manifestPath));
        File::copy(dirname(__DIR__, 4) . '/frontend/publishes/build/manifest.json', $manifestPath);
        test()->beforeApplicationDestroyed(fn (): bool => File::delete($manifestPath));
    }

    app()->register(FrontendServiceProvider::class);

    test()->registerAndMigrateSettings(
        resolve(SettingsMigrationProviderInterface::class)->getSettingMigrations(),
        dirname(__DIR__, 4) . '/frontend/database/settings',
    );

    Blueprint::factory()->theme()->default()->create();
});

afterEach(function (): void {
    foreach (pullThemePreviewOverrideRoots() as $root) {
        File::deleteDirectory($root);
    }

    setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

it('rejects unsigned preview requests', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();

    $url = route('capell.admin.theme-preview', ['theme' => $theme, 'site' => $site, 'page' => $page]);

    // The panel signs the viewer in before the signature is checked.
    test()->get($url)->assertRedirect('/admin/login');
    test()->actingAsAdmin()->get($url)->assertForbidden();
});

it('redirects signed unauthenticated preview requests to admin login', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();

    test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page))
        ->assertRedirect('/admin/login');
});

it('adds a preview token for the selected preset', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    $signer = new ThemePreviewSigner('theme-preview-test-secret');

    app()->instance(ThemePreviewSigner::class, $signer);

    $url = CreateThemePreviewUrlAction::run($theme, $site, $page, 'editorial');
    $query = [];
    $queryString = parse_url($url, PHP_URL_QUERY);
    parse_str(is_string($queryString) ? $queryString : '', $query);

    expect($query)->toHaveKey($signer->tokenParam());

    $token = $query[$signer->tokenParam()] ?? '';
    $context = $signer->contextFromToken(is_string($token) ? $token : '');

    expect($context->previewing)->toBeTrue()
        ->and($context->themeKey)->toBe($theme->key)
        ->and($context->presetKey)->toBe('editorial');
});

it('renders signed theme previews for authenticated admins without authoring surface', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();

    // Defence, not a proven cause: a hosted shard once rendered the default colours here. Pin the colours the
    // preview reads and drop any cached render state, so the assertion cannot depend on earlier tests in the worker.
    Cache::flush();
    expect(data_get(Theme::query()->findOrFail($theme->getKey())->meta, 'colors.primary'))->toBe('12, 34, 56');

    test()->actingAsAdmin();

    $response = test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page));

    $response
        ->assertOk()
        ->assertHeader('Cache-Control');

    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('no-store')
        ->toContain('private');

    $response
        ->assertSee('--color-primary:rgb(12, 34, 56)', false)
        ->assertDontSee('--color-primary:rgb(1, 2, 3)', false)
        ->assertDontSee('data-capell-editor', false)
        ->assertDontSee('signedEditorUrl', false);
});

it('shows a preview only to the person it was made for', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    test()->actingAsAdmin();
    $owner = test()->authenticatedUser();
    $url = CreateThemePreviewUrlAction::run($theme, $site, $page);
    $forNobody = URL::temporarySignedRoute('capell.admin.theme-preview', now()->addHour(), ['theme' => $theme, 'site' => $site, 'page' => $page]);

    test()->actingAs(test()->createUserWithRole('super_admin'))->get($url)->assertForbidden();
    test()->actingAs($owner)->get($url)->assertOk();
    test()->get($forNobody)->assertForbidden();
});

it('shows a preview only while the person may change themes', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    $user = createThemePreviewPanelUser(canAccessPanel: true, assignedSiteIds: collect([$site->getKey()]));
    $user->save();

    $mayChangeThemes = true;
    Gate::before(function (mixed $user, string $ability, array $arguments = []) use (&$mayChangeThemes): ?bool {
        return match (true) {
            ($arguments[0] ?? null) instanceof Theme => $ability === 'update' && $mayChangeThemes,
            ($arguments[0] ?? null) instanceof Page => true,
            default => null,
        };
    });
    test()->actingAs($user);
    $url = CreateThemePreviewUrlAction::run($theme, $site, $page);

    test()->get($url)->assertOk();
    $mayChangeThemes = false;
    test()->get($url)->assertForbidden();
});

it('never lets a preview reach a visitor, a stored page or a search engine', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    config(['capell-frontend.public_render_data_cache' => true]);
    // Both themes changed in the same second, so nothing stored could tell them apart by time.
    Theme::query()->toBase()->update(['updated_at' => now()]);
    Cache::flush();
    $activeTheme = $site->theme_id;
    $public = $page->pageUrls()->with('siteDomain')->firstOrFail()->full_url;

    // The preview comes first: whatever it stored would be what the visitor gets.
    test()->actingAsAdmin();
    $preview = test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page))
        ->assertOk()
        ->assertSee('--color-primary:rgb(12, 34, 56)', false);
    // The same person on the public page sees the theme in use too.
    test()->get($public)->assertDontSee('--color-primary:rgb(12, 34, 56)', false)->assertDontSee('data-theme-preview-bar', false);
    auth()->logout();
    session()->flush();

    test()->get($public)
        ->assertOk()
        ->assertSee('--color-primary:rgb(1, 2, 3)', false)
        ->assertDontSee('--color-primary:rgb(12, 34, 56)', false)
        ->assertDontSee('data-theme-preview-bar', false);

    expect((string) $preview->headers->get('Cache-Control'))->toContain('no-store', 'private')
        ->and($preview->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($site->refresh()->theme_id)->toBe($activeTheme);
});

it('says so in plain words when a theme has no view for the layout of the page', function (string $field): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    resolve(LayoutViewRegistry::class)->registerMaster('capell::only-elsewhere', 'Only elsewhere');
    resolve(LayoutViewRegistry::class)->registerLayout('capell::only-elsewhere', 'Only elsewhere');
    $page->layout?->update(['name' => 'Wide story', 'meta' => [$field => 'capell::only-elsewhere']]);
    test()->actingAsAdmin();

    test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page))
        ->assertNotFound()
        ->assertSee(__('capell-admin::themes_screen.cannot_show_heading', ['theme' => $theme->name]))
        ->assertSee(__('capell-admin::themes_screen.cannot_show_body', ['theme' => $theme->name, 'layout' => 'Wide story']))
        ->assertSee(__('capell-admin::themes_screen.bar_back'))
        ->assertDontSee('only-elsewhere')
        ->assertDontSee(DressThemePreviewAction::MARK)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
})->with(['layout_file', 'master_file']);

it('says that only this person sees it, and leads to the question before a switch', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    test()->actingAsAdmin();

    $html = (string) test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page))->assertOk()->getContent();

    expect($html)
        ->toContain('data-theme-preview-bar', __('capell-admin::themes_screen.use'), __('capell-admin::themes_screen.bar_back'))
        ->toContain(e(__('capell-admin::themes_screen.bar_body', ['site' => $site->name, 'current' => $site->theme->name])))
        ->toContain('action=useTheme')
        ->and(substr_count($html, 'data-theme-preview-bar'))->toBe(1)
        // After the head, so that it wins over a theme which animates the way from page to page.
        ->and(str($html)->after('</head>')->toString())->toContain('@view-transition { navigation: none; }');

    $picture = (string) test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page, pictureOnly: true))->assertOk()->getContent();
    expect($picture)->toContain('name="' . DressThemePreviewAction::MARK . '"')->not->toContain('data-theme-preview-bar');
});

it('keeps links to the pages of the site in the preview and opens every other one beside it', function (): void {
    [$theme, $site] = createThemePreviewTestRecords();
    test()->actingAsAdmin();
    $about = Page::factory()->site($site)->withTranslations(languages: $site->language, slug: 'about')->create();
    $address = $about->pageUrls()->with('siteDomain')->firstOrFail()->full_url;
    $path = (string) parse_url($address, PHP_URL_PATH);
    $response = new Response('<html><head></head><body class="a>b">'
        . '<a class="x" href="' . $address . '?a=1#team">About</a><a href="' . $path . '">About</a>'
        . '<a href="https://example.org' . $path . '">Away</a><a href="#top">Top</a><a href="mailto:a@example.org">Mail</a></body></html>');

    DressThemePreviewAction::run($response, $theme, $site->refresh(), '<b>bar</b>');

    $html = (string) $response->getContent();
    $preview = '/theme-preview/' . $theme->getKey() . '/' . $site->getKey() . '/' . $about->getKey() . '?';
    expect(substr_count($html, $preview))->toBe(2)
        ->and($html)->toContain('#team">About</a>', '<body class="a>b"><b>bar</b>', '<a href="#top">', '<a href="mailto:a@example.org">')
        ->toContain('<a target="_blank" rel="noopener" href="https://example.org' . $path . '">');
});

it('rejects signed preview requests from authenticated users without admin panel access', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();

    test()->actingAs(createThemePreviewPanelUser(
        canAccessPanel: false,
        assignedSiteIds: collect([$site->getKey()]),
    ));

    test()->get(CreateThemePreviewUrlAction::run($theme, $site, $page))
        ->assertForbidden();
});

it('rejects signed preview requests from site-scoped admins for unassigned sites', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();

    $other = Site::factory()->createOne();
    config(['auth.providers.users.model' => TeamScopedPanelUser::class, 'permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(AuthFactory::class)->forgetGuards();

    $outsider = TeamScopedPanelUser::query()->create(['name' => 'Other site editor', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);
    $outsider->assignRoleForSite($other, Role::query()->firstOrCreate(['name' => 'theme-preview-editor', 'guard_name' => 'web']));
    setPermissionsTeamId(null);

    test()->actingAs($outsider)
        ->get(CreateThemePreviewUrlAction::run($theme, $site, $page))
        ->assertForbidden();
});

it('enforces lockdown on a valid signed theme preview', function (): void {
    [$theme, $site, $page] = createThemePreviewTestRecords();
    config(['capell.lockdown.file' => storage_path('framework/testing/theme-preview-lockdown.json')]);
    test()->actingAsAdmin();
    $owner = test()->authenticatedUser();
    $blocked = test()->createUserWithRole('super_admin');
    $store = resolve(LockdownStore::class);
    try {
        $store->activateFor($owner);
        $url = CreateThemePreviewUrlAction::run($theme, $site, $page);
        test()->actingAs($blocked)->get($url)->assertStatus(423);
        auth()->logout();
        test()->get($url)->assertRedirect('/admin/login');
        test()->actingAs($owner)->get($url)->assertOk();
    } finally {
        $store->deactivate();
    }
});
