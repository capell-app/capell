<?php

declare(strict_types=1);

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Support\Routing\LlmsTxtRouteRegistrar;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** @return array{0: Site, 1: string, 2: string, 3: string} */
function llmsTxtSite(): array
{
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $site->translation()->firstOrFail()->update(['title' => 'Acme Gardens']);
    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $guide = Page::factory()->site($site)->withTranslations(data: [
        'title' => 'Pruning roses', 'content' => '<p>Cut above an <strong>outward bud</strong>.</p>',
    ], slug: 'pruning-roses')->published()->createOne(['parent_id' => $home->id, 'meta' => null]);
    $guideTranslation = $guide->translations()->firstOrFail();
    $guideTranslation->update(['meta' => [...(array) $guideTranslation->meta, 'description' => 'When and how to prune.']]);
    Page::factory()->site($site)->withTranslations(data: ['title' => 'Hidden thank-you'], slug: 'thanks')->published()
        ->createOne(['parent_id' => $home->id, 'meta' => ['robots' => ['noindex']]]);
    Page::factory()->site($site)->withTranslations(data: ['title' => 'Kept to ourselves'], slug: 'ourselves')->published()
        ->createOne(['parent_id' => $home->id, 'meta' => ['robots' => 'none']]);
    Page::factory()->site($site)->withTranslations(data: ['title' => 'Unpublished draft'], slug: 'draft')->pending()
        ->createOne(['parent_id' => $home->id, 'meta' => null]);

    return [
        $site,
        $site->siteDomains->firstOrFail()->full_url,
        $home->pageUrls()->whereNull('type')->firstOrFail()->full_url,
        $guide->pageUrls()->whereNull('type')->firstOrFail()->full_url,
    ];
}

it("serves llms.txt listing the site's public pages from free Core", function (): void {
    [, $domainUrl, $homeUrl, $guideUrl] = llmsTxtSite();

    $response = $this->get($domainUrl . '/llms.txt')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/markdown')
        ->and($response->getContent())
        ->toStartWith("# Acme Gardens\n")
        ->toContain('- [Home](' . $homeUrl . ')')
        ->toContain('- [Pruning roses](' . $guideUrl . '): When and how to prune.')
        ->toContain('(' . $domainUrl . '/llms-full.txt)')
        ->not->toContain('Hidden thank-you')
        ->not->toContain('Kept to ourselves')
        ->not->toContain('Unpublished draft');
});

it("serves llms-full.txt with each public page's text", function (): void {
    [, $domainUrl, , $guideUrl] = llmsTxtSite();

    $response = $this->get($domainUrl . '/llms-full.txt')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/markdown')
        ->and($response->getContent())
        ->toStartWith("# Acme Gardens\n")
        ->toContain("## Pruning roses\n\nURL: " . $guideUrl)
        ->toContain('Cut above an outward bud.')
        ->not->toContain('<strong>')
        ->not->toContain('Hidden thank-you')
        ->not->toContain('Kept to ourselves')
        ->not->toContain('Unpublished draft');
});

it("leaves a page's hidden text out of every copy made from it", function (string $output): void {
    [, $domainUrl, , $guideUrl] = llmsTxtSite();
    $guide = Page::query()->whereHas('translations', fn ($query) => $query->where('title', 'Pruning roses'))->firstOrFail();
    $translation = $guide->translations()->firstOrFail();
    $translation->update(['meta' => Arr::except((array) $translation->meta, 'description')]);
    // Only the head is read from the page itself: its body belongs to the layout.
    $read = function () use ($output, $domainUrl, $guideUrl): string {
        $content = (string) $this->get($output === 'head' ? $guideUrl : $domainUrl . '/' . $output)->assertOk()->getContent();

        return $output === 'head' ? Str::before($content, '</head>') : $content;
    };

    // The description falls back to the page's text, so each output prints it while it is shown.
    expect($read())->toContain('Pruning roses')->toContain('Cut above');

    resolve(PublicPageTextRegistry::class)->register(new readonly class($guide->id) implements HidesPublicPageText
    {
        public function __construct(private int $pageId) {}

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            return array_map(fn (Pageable $page): bool => $page->id === $this->pageId && $page->relationLoaded('layout'), $pages);
        }
    });

    expect($read())->toContain('Pruning roses')->not->toContain('Cut above');
})->with(['llms.txt', 'llms-full.txt', 'head']);

it('asks about every listed page in one call', function (): void {
    [, $domainUrl] = llmsTxtSite();
    $rule = new class implements HidesPublicPageText
    {
        /** @var list<int> */
        public array $asked = [];

        public function key(): string
        {
            return 'test';
        }

        public function hidesPublicPageText(array $pages): array
        {
            $this->asked[] = count($pages);

            return array_fill(0, count($pages), false);
        }
    };
    resolve(PublicPageTextRegistry::class)->register($rule);

    $this->get($domainUrl . '/llms-full.txt')->assertOk();

    expect($rule->asked)->toHaveCount(1)->and($rule->asked[0])->toBeGreaterThan(1);
});

it('leaves llms.txt to a route that already owns the path', function (): void {
    [, $domainUrl] = llmsTxtSite();
    $routes = Route::getRoutes();
    $kept = new RouteCollection;
    foreach ($routes->getRoutes() as $route) {
        if (! array_key_exists($route->uri(), LlmsTxtRouteRegistrar::ROUTES)) {
            $kept->add($route);
        }
    }

    Route::setRoutes($kept);
    Route::get('llms.txt', static fn (): string => 'owned by the host')->middleware('web');
    LlmsTxtRouteRegistrar::register();

    expect($this->get($domainUrl . '/llms.txt')->assertOk()->getContent())->toBe('owned by the host')
        ->and($this->get($domainUrl . '/llms-full.txt')->assertOk()->getContent())->toStartWith('# Acme Gardens');
});

/** Load routes the way `route:cache` stores them and the cached route file restores them. */
function loadLlmsTxtRoutesFromCache(RouteCollection $routes): void
{
    foreach ($routes->getRoutes() as $route) {
        $route->prepareForSerialization();
    }

    Route::setCompiledRoutes(eval('return ' . var_export($routes->compile(), true) . ';'));
}

it('serves both files from a cached route list built with them', function (): void {
    [, $domainUrl] = llmsTxtSite();
    loadLlmsTxtRoutesFromCache(Route::getRoutes());

    // Providers boot again on every cached request, so the registrar runs after the cache loads.
    LlmsTxtRouteRegistrar::register();

    $llmsRoutes = collect(Route::getRoutes()->getRoutes())->filter(static fn ($route): bool => $route->uri() === 'llms.txt');

    expect($llmsRoutes)->toHaveCount(1)
        ->and($this->get($domainUrl . '/llms.txt')->assertOk()->getContent())->toStartWith('# Acme Gardens')
        ->and($this->get($domainUrl . '/llms-full.txt')->assertOk()->getContent())->toStartWith('# Acme Gardens');
});

it('serves both files when the cached route list predates them', function (): void {
    [, $domainUrl] = llmsTxtSite();
    $kept = new RouteCollection;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! array_key_exists($route->uri(), LlmsTxtRouteRegistrar::ROUTES)) {
            $kept->add($route);
        }
    }

    loadLlmsTxtRoutesFromCache($kept);
    LlmsTxtRouteRegistrar::register();

    expect($this->get($domainUrl . '/llms.txt')->assertOk()->getContent())->toStartWith('# Acme Gardens')
        ->and($this->get($domainUrl . '/llms-full.txt')->assertOk()->getContent())->toStartWith('# Acme Gardens');
});
