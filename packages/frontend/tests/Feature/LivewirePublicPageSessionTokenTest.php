<?php

declare(strict_types=1);

use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Support\Render\LivewireFrontendResponseRenderer;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Renders a public page that runs Livewire (as every Livewire page type does: Sitemap, Blog, Events
 * and Archive listings) while the visitor has a live session, and returns the HTML the shared cache
 * would be offered.
 */
function livewirePublicPageHtml(): string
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

    app()->instance('request', Request::create($page->pageUrl->full_url, Request::METHOD_GET));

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

it('leaves the Livewire runtime a placeholder to fill and the endpoint to fill it from', function (): void {
    $html = livewirePublicPageHtml();

    expect($html)
        ->toMatch('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf=""/')
        ->toMatch('/<meta\b[^>]*name="csrf-token"[^>]*content=""[^>]*data-csrf-endpoint="[^"]*_capell\/csrf-token"/');
});
