<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Frontend\Actions\GenerateErrorPageCacheAction;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Enums\ErrorPageStatusEnum;
use Capell\Frontend\Exceptions\PublicRenderContractViolationException;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Tests\Support\FencesTestArtefactStore;
use Capell\Frontend\Tests\Support\RecordingStaticErrorPageStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
});

afterEach(function (): void {
    File::delete(resolve(ErrorPageManifestStore::class)->path());
    File::delete(resolve(ErrorPageFallbackManifestStore::class)->path());
});

it('generates static error html per status and updates the manifests', function (): void {
    $store = new class implements StaticErrorPageStore
    {
        use FencesTestArtefactStore;

        /** @var array<string, string> */
        public array $files = [];

        public function exists(string $file): bool
        {
            return array_key_exists($file, $this->files);
        }

        public function path(string $file): ?string
        {
            return $this->exists($file) ? storage_path('framework/testing/' . str_replace('/', '-', $file)) : null;
        }

        public function put(PublicArtefactPermit $permit, string $file, string $contents): void
        {
            $this->files[$file] = $contents;
        }
    };

    $renderer = new class implements ThemePreviewRendererInterface
    {
        /** @var array<int, array<string, mixed>> */
        public array $calls = [];

        public function render(
            Theme $theme,
            Site $site,
            Page $page,
            ?Language $language = null,
            ?SiteDomain $siteDomain = null,
        ): Response {
            $this->calls[] = [
                'language_id' => $language?->id,
                'site_domain_id' => $siteDomain?->id,
                'title' => $page->translation?->title,
                'content' => $page->translation?->content,
            ];

            return new Response('<h1>' . ($page->translation?->title ?? '') . '</h1>');
        }
    };

    app()->instance(StaticErrorPageStore::class, $store);
    app()->instance(ThemePreviewRendererInterface::class, $renderer);

    // Isolate this test from the error-page invalidation observer, which would
    // otherwise regenerate the cache on every model save and double the calls.
    RegenerateSiteErrorPagesAction::allowToRun();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state([
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => '/docs',
            'language_id' => $language->id,
        ])
        ->create();

    $entries = GenerateErrorPageCacheAction::run($siteDomain->site);

    $statuses = ErrorPageStatusEnum::statusValues();
    $prefix = 'error/https.example.test/docs/' . $siteDomain->routing_identity;

    // A file per status, with the /{status}/index.html shape.
    foreach ($statuses as $status) {
        expect($store->files)->toHaveKey($prefix . '/' . $status . '/index.html');
    }

    // One manifest entry per (domain, locale, status).
    expect($entries)->toHaveCount(count($statuses));

    // Renderer invoked once per (domain, locale, status).
    expect($renderer->calls)->toHaveCount(count($statuses));

    // Status-specific copy fed into the renderer (500 headline).
    $page = resolve(PageCreator::class)
        ->createErrorPage($siteDomain->site, $siteDomain->site->getAllLanguages());
    $errorTranslation = $page->translations()->where('language_id', $language->id)->first();
    throw_unless($errorTranslation instanceof Translation, RuntimeException::class, 'Expected error page translation.');
    $errorMeta = $errorTranslation->meta;
    throw_unless(is_array($errorMeta) && isset($errorMeta['error_status_copy']), RuntimeException::class, 'Expected error_status_copy meta.');
    $statusCopy = $errorMeta['error_status_copy'];
    $expected500Title = $statusCopy[500]['headline'];

    $call500 = collect($renderer->calls)->firstWhere('title', $expected500Title);
    throw_unless(is_array($call500), RuntimeException::class, 'Expected renderer call for status 500.');
    expect($call500['content'])->toBe('<p>' . $statusCopy[500]['description'] . '</p>');

    // Site manifest entry recorded with status + file.
    $manifest = resolve(ErrorPageManifestStore::class)->read();
    $firstEntry = data_get($manifest, 'sites.' . $siteDomain->site_id . '.entries.0');
    expect($firstEntry['file'])->toBe($prefix . '/' . $statuses[0] . '/index.html')
        ->and($firstEntry['status'])->toBe($statuses[0]);

    // Generated branding belongs to the full route and never becomes global.
    $fallback = resolve(ErrorPageFallbackManifestStore::class)->read();
    $branding = $fallback['sites'][(string) $siteDomain->site_id]['domains'][0];
    expect($branding['domain'])->toBe('example.test')
        ->and($branding['scheme'])->toBe('https')
        ->and($branding['port'])->toBeNull()
        ->and($branding['path'])->toBe('/docs')
        ->and($branding['locale'])->toBe($language->locale)
        ->and($branding['logo_url'])->toBeString()
        ->and($branding['copy'])->toHaveKey('500')
        ->and($fallback['hosts'])->toBeEmpty()
        ->and($fallback['default']['copy'])->toBeEmpty();
});

it('builds static error pages and branding for the site domain, not the administrator request that triggered them', function (): void {
    $store = new class implements StaticErrorPageStore
    {
        use FencesTestArtefactStore;

        public function exists(string $file): bool
        {
            return false;
        }

        public function path(string $file): ?string
        {
            return null;
        }

        public function put(PublicArtefactPermit $permit, string $file, string $contents): void {}
    };

    $renderer = new class implements ThemePreviewRendererInterface
    {
        /** @var list<string> */
        public array $assetUrls = [];

        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            $this->assetUrls[] = asset('build/app.css') . '|' . url('/');

            return new Response('<h1>Error</h1>');
        }
    };

    app()->instance(StaticErrorPageStore::class, $store);
    app()->instance(ThemePreviewRendererInterface::class, $renderer);
    RegenerateSiteErrorPagesAction::allowToRun();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state(['scheme' => 'https', 'domain' => 'www.example.test', 'path' => '/', 'language_id' => $language->id])
        ->create();

    $adminRequest = Request::create('https://admin.internal.test/admin/pages');
    app()->instance('request', $adminRequest);

    GenerateErrorPageCacheAction::run($siteDomain->site);

    expect($renderer->assetUrls)->not->toBeEmpty();

    foreach ($renderer->assetUrls as $urls) {
        expect($urls)->toContain('https://www.example.test/build/app.css')
            ->and($urls)->not->toContain('admin.internal.test');
    }

    $branding = resolve(ErrorPageFallbackManifestStore::class)->read()['sites'][(string) $siteDomain->site_id]['domains'][0];

    expect($branding['logo_url'])->toStartWith('https://www.example.test/')
        ->and(request())->toBe($adminRequest)
        ->and(url('/'))->toStartWith('https://admin.internal.test');
});

it('shows the formatted heading of the error page only where it says the headline of that status', function (): void {
    $store = new RecordingStaticErrorPageStore;
    app()->instance(StaticErrorPageStore::class, $store);
    app()->instance(ThemePreviewRendererInterface::class, new class implements ThemePreviewRendererInterface
    {
        public function render(Theme $theme, Site $site, Page $page, ?Language $language = null, ?SiteDomain $siteDomain = null): Response
        {
            return new Response('<h1>' . e(PageHeading::show(PageHeading::ofTitle($page->translation), $page->translation?->title)) . '</h1>');
        }
    });
    RegenerateSiteErrorPagesAction::allowToRun();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()->state(['scheme' => 'https', 'domain' => 'example.test', 'path' => '/', 'language_id' => $language->id])->create();
    $words = resolve(PageCreator::class)->createErrorPage($siteDomain->site, $siteDomain->site->getAllLanguages())->translations()->where('language_id', $language->id)->sole();
    $words->update(['title' => 'Page not found', 'meta' => [
        ...(array) $words->meta,
        'title_html' => 'Page <em>not found</em>',
        'error_status_copy' => [404 => ['headline' => 'Page not found', 'description' => 'Gone'], 500 => ['headline' => 'Something broke', 'description' => 'Sorry']],
    ]]);

    GenerateErrorPageCacheAction::run($siteDomain->site);

    $pageOf = static fn (int $status): string => (string) collect($store->files)->first(static fn (string $html, string $file): bool => str_ends_with($file, '/' . $status . '/index.html'));

    expect($pageOf(404))->toBe('<h1>Page <em>not found</em></h1>')
        ->and($pageOf(500))->toBe('<h1>Something broke</h1>');
});

it('rejects and does not store error page html that fails the public render contract', function (): void {
    $store = new class implements StaticErrorPageStore
    {
        use FencesTestArtefactStore;

        /** @var array<string, string> */
        public array $files = [];

        public function exists(string $file): bool
        {
            return array_key_exists($file, $this->files);
        }

        public function path(string $file): ?string
        {
            return $this->exists($file) ? storage_path('framework/testing/' . str_replace('/', '-', $file)) : null;
        }

        public function put(PublicArtefactPermit $permit, string $file, string $contents): void
        {
            $this->files[$file] = $contents;
        }
    };

    $renderer = new class implements ThemePreviewRendererInterface
    {
        public function render(
            Theme $theme,
            Site $site,
            Page $page,
            ?Language $language = null,
            ?SiteDomain $siteDomain = null,
        ): Response {
            return new Response('<h1>Error</h1><!-- vendor/capell-app/admin leaked here -->');
        }
    };

    app()->instance(StaticErrorPageStore::class, $store);
    app()->instance(ThemePreviewRendererInterface::class, $renderer);

    RegenerateSiteErrorPagesAction::allowToRun();

    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()
        ->state([
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => '/docs',
            'language_id' => $language->id,
        ])
        ->create();

    expect(fn () => GenerateErrorPageCacheAction::run($siteDomain->site))
        ->toThrow(PublicRenderContractViolationException::class);

    expect($store->files)->toBeEmpty();
});

it('writes no static error page while the public-read rules of its site are time-bounded', function (): void {
    $store = new RecordingStaticErrorPageStore;
    app()->instance(StaticErrorPageStore::class, $store);
    RegenerateSiteErrorPagesAction::allowToRun();
    $language = Language::factory()->english()->create();
    $siteDomain = SiteDomain::factory()->state(['scheme' => 'https', 'domain' => 'embargoed.example.test', 'language_id' => $language->id])->create();
    resolve(PublicPageReadEligibilityRegistry::class)->register(new readonly class((int) $siteDomain->site_id) implements PublicPageReadEligibility, SchedulesPublicReadTransitions
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function __construct(private int $embargoedSite) {}

        public function key(): string
        {
            return 'error-page-embargo';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }

        public function nextPublicReadTransitionAfter(CarbonImmutable $now, ?int $siteId = null): ?CarbonImmutable
        {
            return $siteId === null || $siteId === $this->embargoedSite ? $now->addHour() : null;
        }
    });

    $entries = GenerateErrorPageCacheAction::run($siteDomain->site);

    // Served without Laravel, so not written: Laravel renders these errors instead.
    expect($store->files)->toBe([])
        ->and($entries)->toBe([]);
});
