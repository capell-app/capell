<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Page\LayoutSelect;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\SiteDomains\SiteDomainAddressing;
use Capell\Marketplace\Services\MarketplaceClient;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\QueryMatcher;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Workbench\App\Providers\ScreenshotWorkbenchServiceProvider;
use Workbench\App\Support\ActionScreenshotFixture;
use Workbench\App\Support\RecordStateScreenshotFixture;
use Workbench\App\Support\ScreenshotTranslationTabs;

uses(CreatesAdminUser::class)
    ->group('admin');

beforeEach(function (): void {
    require dirname(__DIR__, 5) . '/workbench/routes/screenshot-fixtures.php';

    Page::factory()->createOne();
});

it('initializes idempotent record-state fixtures at actual Filament list and edit URLs', function (): void {
    test()->actingAsAdmin();

    expect(RecordStateScreenshotFixture::media())->toBeNull();

    RecordStateScreenshotFixture::initialize();

    $pagesUrl = RecordStateScreenshotFixture::pagesUrl();
    $layoutsUrl = RecordStateScreenshotFixture::layoutsUrl();
    $pageEditUrl = RecordStateScreenshotFixture::pageEditUrl();
    $mediaListUrl = RecordStateScreenshotFixture::mediaListUrl();
    $mediaEditUrl = RecordStateScreenshotFixture::mediaEditUrl();

    $page = RecordStateScreenshotFixture::page();
    $layout = RecordStateScreenshotFixture::disabledLayout();
    $media = RecordStateScreenshotFixture::media();
    $pageUrl = PageUrl::query()->where('pageable_id', $page->getKey())->sole();

    assert($media instanceof Media);

    expect($pagesUrl)->toBe(PageResource::getUrl('index'))
        ->and($layoutsUrl)->toBe(LayoutResource::getUrl('index'))
        ->and($pageEditUrl)->toBe(PageResource::getUrl('edit', ['record' => $page]))
        ->and($mediaListUrl)->toBe(MediaResource::getUrl('index'))
        ->and($mediaEditUrl)->toBe(MediaResource::getUrl('edit', ['record' => $media]))
        ->and($page->visible_from?->isFuture())->toBeTrue()
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled)
        ->and($pageUrl->status)->toBeFalse()
        ->and($layout->status)->toBeFalse()
        ->and($layout->pages()->count())->toBe(0)
        ->and($media->file_name)->toBe('record-state-image.svg')
        ->and($media->mime_type)->toBe('image/svg+xml')
        ->and($media->usage_count)->toBe(0)
        ->and(AssetAttachment::query()->where('asset_id', (string) $media->getKey())->count())->toBe(0)
        ->and(LayoutSelect::make('layout_id')->isHtmlAllowed())->toBeTrue();

    test()->get($mediaListUrl)
        ->assertSuccessful()
        ->assertSee('record-state-image.svg')
        ->assertSee('No tracked uses');

    RecordStateScreenshotFixture::initialize();

    $reinitializedMedia = RecordStateScreenshotFixture::media();

    assert($reinitializedMedia instanceof Media);

    expect(RecordStateScreenshotFixture::pagesUrl())->toBe($pagesUrl)
        ->and(RecordStateScreenshotFixture::page()->getKey())->toBe($page->getKey())
        ->and(RecordStateScreenshotFixture::disabledLayout()->getKey())->toBe($layout->getKey())
        ->and($reinitializedMedia->getKey())->toBe($media->getKey());
});

it('keeps screenshot fixture routes off the admin panel path', function (): void {
    $fixtureUris = collect(Route::getRoutes()->getRoutes())
        ->map(static fn (IlluminateRoute $route): string => $route->uri())
        ->filter(static fn (string $uri): bool => str_contains($uri, 'screenshot-fixtures'));

    expect($fixtureUris)->not->toBeEmpty()
        ->and($fixtureUris->filter(static fn (string $uri): bool => str_starts_with($uri, 'admin/'))->all())->toBe([]);
});

it('denies guests access to record-state fixture routes', function (): void {
    test()->get('/screenshot-fixtures/record-states/pages')
        ->assertForbidden();
});

it('uses a separate display-only site for site-domain relation captures', function (): void {
    test()->actingAsAdmin();
    RecordStateScreenshotFixture::initialize();

    $site = RecordStateScreenshotFixture::site();

    expect($site->siteDomains()->pluck('domain')->all())->toBe(['documentation.example'])
        ->and($site->default)->toBeFalse()
        ->and(RecordStateScreenshotFixture::siteEditUrl())->toBe(SiteResource::getUrl('edit', ['record' => $site]));

    RecordStateScreenshotFixture::initialize();

    expect(RecordStateScreenshotFixture::site()->getKey())->toBe($site->getKey())
        ->and($site->siteDomains()->count())->toBe(1);
});

it('does not expose a screenshot fixture login endpoint', function (): void {
    // Request the domain the beforeEach fixture site actually owns. Hitting an
    // arbitrary/default host here would route through
    // SiteResolveStep::handle()'s capell-frontend.redirect_default_site branch
    // (enabled by default, packages/frontend/config/capell-frontend.php) before
    // page resolution ever runs, turning ANY unmatched path on a foreign host
    // into a 302 to the canonical domain — a real, unrelated frontend feature,
    // not a screenshot-fixture route leak. Targeting the resolvable site's own
    // domain (with its own path prefix, if any) isolates what this test is
    // actually meant to prove, without writing to the domain (a save() here
    // fires cache-invalidation listeners unrelated to this assertion).
    $domain = Site::query()->firstOrFail()->siteDomains()->firstOrFail();
    $prefix = SiteDomainAddressing::normalizePath($domain->path);
    $prefix = $prefix === '/' ? '' : $prefix;

    test()->get($domain->root_url . $prefix . '/screenshot-fixtures/login')
        ->assertNotFound();
});

it('denies authenticated users without admin-panel access to record-state fixture routes', function (): void {
    test()->actingAsUser()
        ->get('/screenshot-fixtures/record-states/pages')
        ->assertForbidden();
});

it('redirects authenticated requests to seeded Filament surfaces without writing fixture records', function (): void {
    test()->actingAsAdmin();
    RecordStateScreenshotFixture::initialize();

    DB::enableQueryLog();

    test()->get('/screenshot-fixtures/record-states/pages')
        ->assertRedirect(PageResource::getUrl('index'));

    test()->get('/screenshot-fixtures/record-states/layouts')
        ->assertRedirect(LayoutResource::getUrl('index'));

    test()->get('/screenshot-fixtures/record-states/page-editor')
        ->assertRedirect(RecordStateScreenshotFixture::pageEditUrl());

    test()->get('/screenshot-fixtures/record-states/media')
        ->assertRedirect(MediaResource::getUrl('index'));

    test()->get('/screenshot-fixtures/record-states/media-editor')
        ->assertRedirect(RecordStateScreenshotFixture::mediaEditUrl());

    $queries = QueryMatcher::normalise(collect(DB::getQueryLog())->pluck('query')->implode(' '));

    expect($queries)->toContain('from pages')
        ->not->toContain('insert into pages')
        ->not->toContain('update pages')
        ->not->toContain('insert into layouts')
        ->not->toContain('update layouts')
        ->not->toContain('insert into media')
        ->not->toContain('update media');
});

it('prefills localized media metadata on the deterministic editor despite earlier unrelated media', function (): void {
    test()->actingAsAdmin();
    $unrelated = Media::factory()->createOne([
        'name' => 'Earlier unrelated image',
        'model_type' => Page::query()->firstOrFail()->getMorphClass(),
        'model_id' => Page::query()->firstOrFail()->getKey(),
    ]);
    RecordStateScreenshotFixture::initialize();
    RecordStateScreenshotFixture::initialize();
    $media = RecordStateScreenshotFixture::media();
    assert($media instanceof Media);
    $languageId = RecordStateScreenshotFixture::page()->site->language_id;

    expect($unrelated->getKey())->toBeLessThan($media->getKey());
    test()->get('/screenshot-fixtures/record-states/media-editor')
        ->assertRedirect(MediaResource::getUrl('edit', ['record' => $media]));

    expect($media->translations()->count())->toBe(1)
        ->and($media->translations()->sole()->language_id)->toBe($languageId)
        ->and($media->usage_count)->toBe(0)
        ->and(AssetAttachment::query()->where('asset_id', (string) $media->getKey())->count())->toBe(0);

    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
        ->assertSuccessful()
        ->assertSchemaStateSet(function (array $state) use ($languageId): void {
            expect((int) $state['primary']['language_id'])->toBe((int) $languageId)
                ->and(array_diff_key($state['primary'], ['language_id' => true]))->toBe([
                    'title' => 'Unused editorial image',
                    'meta' => [
                        'alt' => 'A white circle with a navy plus sign above blue waves',
                        'caption' => 'An editorial image ready to attach to a page',
                        'credit' => 'Capell',
                        'decorative' => false,
                    ],
                ])->and($state['translations'])->toBe([]);
        });
});

it('uses the configured screenshot port for the local marketplace fixture', function (): void {
    config()->set('screenshot.port', 18147);
    new ScreenshotWorkbenchServiceProvider(app())->register();

    expect(config('capell-marketplace.marketplace.web_url'))->toBe('http://127.0.0.1:18147');
});

it('serves the marketplace detail fixture through the https-only marketplace client', function (): void {
    $provider = new ScreenshotWorkbenchServiceProvider(app());
    $provider->register();
    $provider->boot();

    expect(resolve(MarketplaceClient::class)->getExtensionDetail('seo-suite')?->name)->toBe('Advanced SEO Suite');
});

it('seeds reusable action screenshot records and protects their routes', function (): void {
    test()->actingAsAdmin();
    ActionScreenshotFixture::initialize();
    $child = Page::query()->where('name', 'Screenshot child page')->firstOrFail();
    $parent = Page::query()->where('name', 'Screenshot parent page')->firstOrFail();
    expect($child->parent_id)->toBe($parent->getKey())
        ->and($child->site_id)->toBe($parent->site_id)
        ->and(Site::query()->where('name', 'Screenshot French site')->firstOrFail()->language->code)->toBe('fr-shot');
    test()->get('/screenshot-fixtures/actions/parent')->assertRedirect(ActionScreenshotFixture::parentHintUrl());
    test()->get('/screenshot-fixtures/actions/site')->assertRedirect(ActionScreenshotFixture::createUrl());
    ActionScreenshotFixture::initialize();
    expect(Page::query()->where('name', 'Screenshot child page')->count())->toBe(1)
        ->and(Site::query()->where('name', 'Screenshot French site')->count())->toBe(1);
});

it('stores the translation tab orientation for the screenshot session and rejects unknown values', function (): void {
    test()->actingAsAdmin();

    RecordStateScreenshotFixture::initialize();

    test()->get('/screenshot-fixtures/translation-tabs/vertical')
        ->assertRedirect()
        ->assertSessionHas(ScreenshotTranslationTabs::SESSION_KEY, 'vertical');

    $translatedPage = ScreenshotTranslationTabs::translatedPage();

    expect($translatedPage->translations()->count())->toBe(4)
        ->and($translatedPage->site->languages()->where('code', 'de-shot')->exists())->toBeTrue()
        ->and(RecordStateScreenshotFixture::page()->translations()->count())->toBe(1);

    test()->get('/screenshot-fixtures/translation-tabs/diagonal')->assertNotFound();
});

it('applies the stored translation tab orientation to later requests only when it is valid', function (string $stored, string $expected): void {
    config()->set('capell-admin.translation_tabs_orientation', 'horizontal');

    session()->put(ScreenshotTranslationTabs::SESSION_KEY, $stored);

    ScreenshotTranslationTabs::apply();

    expect(config('capell-admin.translation_tabs_orientation'))->toBe($expected);
})->with([
    'vertical is applied' => ['vertical', 'vertical'],
    'unknown value is ignored' => ['diagonal', 'horizontal'],
]);
