<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Frontend\Actions\CompleteLivewireRuntimeAction;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\Security\PublicLivewireScripts;
use Capell\Frontend\Tests\Fixtures\KeepsPagesAsACacheWould;
use Capell\Frontend\Tests\Fixtures\Livewire\PublicCounterComponent;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** A plain Blade page: nothing declares Livewire to the runtime manifest. */
function undeclaredLivewirePageUrl(string $title = 'Contact'): string
{
    $site = Site::query()->first();

    if (! $site instanceof Site) {
        $language = Language::factory()->english()->create();
        $site = Site::factory()
            ->theme(Theme::factory()->defaultMeta()->create())
            ->withTranslations($language, siteDomainData: ['default' => true, 'domain' => 'localhost', 'scheme' => 'http', 'path' => null])
            ->create(['language_id' => $language->id]);
    }

    $page = Page::factory()
        ->site($site)
        ->layout(Layout::factory()->site($site)->create())
        ->withTranslations($site->language, ['title' => $title])
        ->create();

    return $page->load('pageUrl.siteDomain')->pageUrl->full_url;
}

function putUndeclaredCounterOnEveryPage(): void
{
    Livewire::component('undeclared-counter', PublicCounterComponent::class);
    resolve(RenderHookRegistry::class)->registerCallable(
        RenderHookLocation::BodyEnd,
        static fn (): string => Blade::render("@livewire('undeclared-counter')"),
    );

    $registry = new CapellPackageRegistry;
    $registry->fill(['vendor/counter' => CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/counter',
        surfaces: ['frontend'],
        overrides: ['capabilities' => ['requires-livewire']],
    ))]);
    app()->instance(CapellPackageRegistry::class, $registry);
}

beforeEach(function (): void {
    $manifestPath = public_path('vendor/capell-frontend/manifest.json');

    if (! File::exists($manifestPath)) {
        File::ensureDirectoryExists(dirname($manifestPath));
        File::copy(dirname(__DIR__, 2) . '/publishes/build/manifest.json', $manifestPath);
        test()->beforeApplicationDestroyed(fn (): bool => File::delete($manifestPath));
    }

    KeepsPagesAsACacheWould::$pages = [];
    resolve(Router::class)->prependMiddlewareToGroup('capell-frontend', KeepsPagesAsACacheWould::class);
});

it('hands a page cache the script a component needs, though nothing declared the component', function (): void {
    putUndeclaredCounterOnEveryPage();

    $served = (string) $this->get(undeclaredLivewirePageUrl())->assertOk()->getContent();
    [$stored] = KeepsPagesAsACacheWould::$pages;

    expect($stored)
        ->toContain('wire:snapshot')
        ->toMatch('#<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf=""#')
        ->toContain('capellLivewireCsrfHydration')
        ->toContain('capellLivewireStaleSnapshotReload')
        ->and(substr_count($stored, '[wire\:loading][wire\:loading]'))->toBe(1)
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($stored))->toBeFalse()
        // The first visitor gets one runtime, not a second one from Livewire's own late injection.
        ->and(substr_count($served, 'data-update-uri='))->toBe(1)
        ->and(substr_count($served, '[wire\:loading][wire\:loading]'))->toBe(1);
});

it('completes every page drawn in one process, not only the first', function (): void {
    putUndeclaredCounterOnEveryPage();
    $urls = [undeclaredLivewirePageUrl('Contact'), undeclaredLivewirePageUrl('Offers')];

    foreach ($urls as $url) {
        app()->instance('request', $request = Request::create($url));
        $kernel = resolve(Kernel::class);
        $kernel->terminate($request, $kernel->handle($request));
    }

    expect(KeepsPagesAsACacheWould::$pages)->toHaveCount(2)
        ->each->toContain('data-update-uri=');
});

it('lets the layout of every page drawn in one process write the script, also without a component', function (): void {
    // As a layout does on a page that says it uses Livewire.
    resolve(RenderHookRegistry::class)->registerCallable(
        RenderHookLocation::BodyEnd,
        static fn (): string => PublicLivewireScripts::render(),
    );

    foreach (['Contact', 'Offers'] as $title) {
        $this->get(undeclaredLivewirePageUrl($title))->assertOk();
    }

    expect(KeepsPagesAsACacheWould::$pages)->toHaveCount(2)
        ->each->toContain('data-update-uri=');
});

it('adds nothing to a page without a component', function (): void {
    $this->get(undeclaredLivewirePageUrl())->assertOk();

    expect(KeepsPagesAsACacheWould::$pages[0])->not->toContain('data-update-uri')
        ->not->toContain('[wire\:loading]')
        ->not->toContain('capellLivewire');
});

it('leaves HTML alone that starts its own components or is not a whole page', function (string $html, string $contentType): void {
    $response = new Response($html, SymfonyResponse::HTTP_OK, ['Content-Type' => $contentType]);

    CompleteLivewireRuntimeAction::run($response);

    expect($response->getContent())->toBe($html);
})->with([
    'a code sample' => ['<html><head></head><body><code>&lt;div wire:snapshot="{}"&gt;</code></body></html>', 'text/html'],
    'its own script tag' => ['<html><body><div wire:snapshot="{}"></div><script src="/livewire.js" data-update-uri="/update"></script></body></html>', 'text/html'],
    'a bundle the host builds' => ['<html><body><div wire:snapshot="{}"></div><script data-navigate-once="true">window.livewireScriptConfig = {};</script></body></html>', 'text/html'],
    'words about Livewire' => ['<html><body><p>Livewire writes wire:snapshot on a component.</p></body></html>', 'text/html'],
    'a fragment' => ['<div wire:snapshot="{}"></div>', 'text/html'],
    'JSON' => ['{"html":"<body><div wire:snapshot=1></div></body>"}', 'application/json'],
]);

it('gives everything it adds the nonce of the page', function (): void {
    Vite::useCspNonce('page-nonce');
    $response = new Response('<html><head></head><body><div wire:snapshot="{}"></div></body></html>', SymfonyResponse::HTTP_OK, ['Content-Type' => 'text/html']);

    CompleteLivewireRuntimeAction::run($response);

    $html = (string) $response->getContent();
    preg_match_all('#<(?:script|style)\b[^>]*>#', $html, $tags);

    expect(PublicLivewireScripts::missingFrom($html))->toBeFalse()
        ->and($tags[0])->toHaveCount(4)
        ->each->toContain('nonce="page-nonce"');
});
