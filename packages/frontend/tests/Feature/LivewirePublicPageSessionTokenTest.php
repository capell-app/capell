<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Contracts\HtmlMinifier;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Render\LivewireFrontendResponseRenderer;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

/**
 * Swaps in a layout that prints Livewire the way a host theme still does, with the stock
 * `@livewireScripts` directive instead of `PublicLivewireScripts::render()`.
 */
function useStockLivewireLayout(): void
{
    $directory = sys_get_temp_dir() . '/capell-stock-livewire-layout-' . bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory . '/app.blade.php', <<<'BLADE'
        <!DOCTYPE html>
        <html lang="en">
            <x-capell::app.head
                :livewire-enabled="true"
                :runtime-manifest="$runtimeManifest ?? null"
                :resource-plan="$resourcePlan ?? null"
            />
            <body>
                {{ $slot }}
                @livewireScripts
            </body>
        </html>
        BLADE);

    view()->getFinder()->prependNamespace('capell', [$directory]);
    view()->flushFinderCache();
}

/**
 * Renders a public page that runs Livewire (as every Livewire page type does: Sitemap, Blog, Events
 * and Archive listings) while the visitor has a live session, and returns the HTML the shared cache
 * would be offered.
 */
function livewirePublicPageHtml(?Closure $before = null, bool $stockLayout = false): string
{
    if ($stockLayout) {
        useStockLivewireLayout();
    }

    // The visitor's session is live, so Livewire has a token to bake in.
    session()->start();
    session()->regenerateToken();

    $language = Language::factory()->english()->create();
    $theme = Theme::factory()->defaultMeta()->create();
    $site = Site::factory()
        ->theme($theme)
        ->withTranslations($language, siteDomainData: [
            'default' => true,
            'domain' => 'localhost',
            'scheme' => 'http',
            'path' => null,
        ])
        ->create(['language_id' => $language->id]);
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Listing'])
        ->create(['meta' => ['rendering_strategy' => RenderingStrategyEnum::FullLivewire->value]]);
    $page->load('pageUrl.siteDomain');

    $request = Request::create($page->pageUrl->full_url, Request::METHOD_GET);
    app()->instance('request', $request);

    if ($before instanceof Closure) {
        $before($request);
    }

    resolve(FrontendState::class)
        ->withSite($site)
        ->withLanguage($language)
        ->withPage($page)
        ->withLayout($layout)
        ->withTheme($theme)
        ->withDomain($site->siteDomains->first())
        ->withRelativePath($page->pageUrl->url)
        ->setEffectiveUrl($page->pageUrl->url);

    $response = (new LivewireFrontendResponseRenderer)->render(new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: $layout,
        theme: $theme,
    ));

    throw_unless($response instanceof Response, RuntimeException::class, 'Expected the Livewire renderer to return an HTTP response.');

    return (string) $response->getContent();
}

it('renders a Livewire page without the visitor session token, so the shared cache can store it', function (): void {
    $html = livewirePublicPageHtml();
    $token = csrf_token();

    expect($token)->toBeString()->not->toBe('')
        ->and($html)->toContain('data-update-uri')
        ->and($html)->not->toContain($token)
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($html))->toBeFalse();
});

/** The bytes of the inline fill-in script as the page prints them: what a hash-based CSP has to authorise. */
function printedHydrationScript(string $html): string
{
    throw_unless(preg_match('#<script\b[^>]*>((?:(?!</script>).)*?capellLivewireCsrfHydration.*?)</script>#s', $html, $printed) === 1, RuntimeException::class, 'The page does not print the fill-in script.');

    return $printed[1];
}

it('leaves the Livewire runtime a placeholder to fill and the script that fills it, in the page itself', function (): void {
    $html = livewirePublicPageHtml();

    expect($html)
        ->toMatch('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf=""/')
        ->toMatch('/<script\b[^>]*data-livewire-csrf-endpoint="\/_capell\/csrf-token"[^>]*>/')
        // The script makes the meta tag itself, so the HTML carries no empty one for a layout to inherit.
        ->not->toMatch('/<meta\b[^>]*name="csrf-token"/')
        // The Livewire renderer does not print the resource plan's body-end scripts, so the fill-in
        // script has to sit beside the tag, ahead of it.
        ->and(strpos($html, 'capellLivewireCsrfHydration'))->toBeInt()->toBeLessThan((int) strpos($html, 'data-update-uri'));
});

it('offers the CSP hash of the fill-in script exactly as the page prints it', function (): void {
    $html = livewirePublicPageHtml();

    expect(ResolveCspHashSourcesAction::run()->script)->toContain(CspHashSource::forContent(printedHydrationScript($html)));
});

it('keeps the fill-in script byte for byte when HTML minification is on', function (): void {
    $html = resolve(HtmlMinifier::class)->minify(livewirePublicPageHtml());

    expect(ResolveCspHashSourcesAction::run()->script)->toContain(CspHashSource::forContent(printedHydrationScript($html)));
});

it('keeps the Livewire session token when the visitor is signed in or the response is private, as such a page is never stored', function (Closure $before): void {
    $html = livewirePublicPageHtml($before);

    expect($html)->toContain('data-csrf="' . csrf_token() . '"')
        ->not->toContain('data-livewire-csrf-endpoint')
        ->not->toContain('capellLivewireCsrfHydration');
})->with([
    'signed in' => [fn () => test()->actingAs(User::factory()->createOne())],
    'marked private' => [PrivateFrontendResponse::mark(...)],
]);

it("gives the fill-in script the same nonce as Livewire's tag when one is set", function (): void {
    Vite::useCspNonce('test-nonce');

    $html = livewirePublicPageHtml();

    expect($html)
        ->toMatch('/<script\b[^>]*nonce="test-nonce"[^>]*data-livewire-csrf-endpoint=/')
        ->toMatch('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*nonce="test-nonce"/');
});

/**
 * The token Livewire's browser runtime would send for this page: the csrf-token meta tag when the
 * page has one (empty or not), otherwise the script tag's data-csrf attribute.
 */
function tokenLivewireWouldSend(string $html): string
{
    if (preg_match('/<meta\b[^>]*name="csrf-token"[^>]*>/', $html, $meta) === 1) {
        return preg_match('/\bcontent="([^"]*)"/', $meta[0], $content) === 1 ? $content[1] : '';
    }

    throw_unless(preg_match('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf="([^"]*)"/', $html, $script) === 1, RuntimeException::class, 'The page has no Livewire script tag.');

    return $script[1];
}

it("leaves a layout that still uses the stock Livewire directive the working token Livewire's runtime would send, not an empty one", function (): void {
    $html = livewirePublicPageHtml(stockLayout: true);

    expect($html)->not->toContain('capellLivewireCsrfHydration')
        ->and(tokenLivewireWouldSend($html))->toBe(csrf_token())
        ->and(tokenLivewireWouldSend($html))->not->toBe('');
});

it('prints no empty token meta tag for a layout that still uses the stock Livewire directive', function (): void {
    $html = livewirePublicPageHtml(stockLayout: true);

    expect($html)
        ->toContain('data-csrf="' . csrf_token() . '"')
        ->not->toContain('capellLivewireCsrfHydration')
        ->not->toMatch('/<meta\b[^>]*name="csrf-token"/');
});
