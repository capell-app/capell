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

/**
 * Renders a public page that runs Livewire (as every Livewire page type does: Sitemap, Blog, Events
 * and Archive listings) while the visitor has a live session, and returns the HTML the shared cache
 * would be offered.
 */
function livewirePublicPageHtml(?Closure $before = null): string
{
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
    throw_unless(preg_match('#<script>((?:(?!</script>).)*?capellLivewireCsrfHydration.*?)</script>#s', $html, $printed) === 1, RuntimeException::class, 'The page does not print the fill-in script.');

    return $printed[1];
}

it('leaves the Livewire runtime a placeholder to fill and the script that fills it, in the page itself', function (): void {
    $html = livewirePublicPageHtml();

    expect($html)
        ->toMatch('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf=""/')
        ->toMatch('/<meta\b[^>]*name="csrf-token"[^>]*content=""[^>]*data-livewire-csrf-endpoint="\/_capell\/csrf-token"/')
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
