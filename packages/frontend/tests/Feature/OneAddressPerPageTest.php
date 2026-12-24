<?php

declare(strict_types=1);

use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\UrlParamTypeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Redirects\PageUrlRedirectResolver;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/*
 * Each page has one address, for search engines and stored copies. A path that
 * spells it differently moves there permanently.
 */

const ONE_ADDRESS_HOST = 'http://one-address.example.test:8125';

beforeEach(function (): void {
    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
        // Counting visits is not part of this.
        'capell.analytics.collection_enabled' => false,
    ]);
    app()->instance(RedirectResolver::class, resolve(PageUrlRedirectResolver::class));
});

/** @return array{Site, Language, Language} */
function oneAddressSite(bool $frenchFallsBack = false): array
{
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne($frenchFallsBack ? ['fallback_language_id' => $english->id] : []);
    $site = Site::factory()->language($english)->withTranslations([$english, $french], siteDomainData: [
        'domain' => 'one-address.example.test', 'scheme' => 'http', 'port' => 8125, 'path' => null,
    ])->createOne();
    $site->siteDomains()->where('language_id', $french->id)->sole()->update(['path' => '/fr']);

    return [$site, $english, $french];
}

/** @param array<string, string>|null $urlParams */
function oneAddressPage(Site $site, Language $language, string $url, ?array $urlParams = null): Page
{
    $factory = Page::factory()->site($site)->withTranslations([$language], slug: 'page-' . uniqid())->published();

    if ($urlParams !== null) {
        $factory = $factory->for(Blueprint::factory()->page()->meta(['url_params' => $urlParams]));
    }

    $page = $factory->createOne(['content_structure_override' => ContentStructure::Html->value]);
    $page->translations()->where('language_id', $language->id)->sole()->update([
        'title' => 'Marker for ' . $url,
        'content' => '<p>Body of ' . $url . '</p>',
    ]);
    $page->pageUrls()->where('language_id', $language->id)->update(['url' => $url]);

    return $page;
}

/** Through the kernel: Laravel's test client trims the slashes and spaces this file is about. */
function oneAddressVisit(string $path, string $method = 'GET'): Response
{
    $request = Request::create(ONE_ADDRESS_HOST . '/', $method);
    $request->server->set('REQUEST_URI', $path === '' ? '/' : $path);
    $request->server->set('QUERY_STRING', explode('?', $path, 2)[1] ?? '');

    // Again from its server values, as PHP hands a request over; Request::create() refuses some paths.
    parse_str($request->server->getString('QUERY_STRING'), $query);

    return resolve(Kernel::class)->handle($request->duplicate($query));
}

function expectMovesTo(string $path, string $address, string $method = 'GET'): void
{
    $response = oneAddressVisit($path, $method);

    expect($response->getStatusCode())->toBe(301, $path)
        ->and($response->headers->get('Location'))->toBe(ONE_ADDRESS_HOST . $address, $path)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=3600')
        // A shared cache may keep the move only when it carries no visitor's cookie.
        ->and($response->headers->hasCacheControlDirective('public') && $response->headers->getCookies() !== [])->toBeFalse();

    // The page's own address answers itself, so a visitor is moved once.
    expect(oneAddressVisit($address, $method)->getStatusCode())->toBe(200, $address);
}

it("moves another spelling to the page's own address", function (string $stored, string $typed): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, $stored);

    expect(oneAddressVisit($stored)->getStatusCode())->toBe(200);
    expectMovesTo($typed, $stored);
})->with([
    'a capital letter' => ['/about-us', '/About-Us'],
    'small letters for an address with capitals' => ['/About-Us', '/about-us'],
    'a slash at the end' => ['/about-us', '/about-us/'],
    'two slashes at the end' => ['/about-us', '/about-us//'],
    'two slashes at the start' => ['/about-us', '//about-us'],
    'a doubled slash inside' => ['/about/team', '/about//team'],
    'an encoded letter' => ['/about-us', '/%61bout-us'],
    'an encoded dash' => ['/about-us', '/about%2Dus'],
    'an encoded slash' => ['/about/team', '/about%2Fteam'],
    'an encoded slash in small letters' => ['/about/team', '/about%2fteam'],
    'an encoded space at the end' => ['/about-us', '/about-us%20'],
    'an accent for a plain letter' => ['/cafe', '/caf%C3%A9'],
    'a capital accent for a plain letter' => ['/cafe', '/CAF%C3%89'],
    'an accent sent as bytes' => ['/cafe', '/café'],
    'small hexadecimal digits' => ['/caf%C3%A9', '/caf%c3%a9'],
    'a capital accent' => ['/caf%C3%A9', '/CAF%C3%89'],
    'an encoded colon' => ['/a:b', '/a%3Ab'],
]);

it("answers not found for a plain letter where the page's address has an accent", function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/caf%C3%A9');

    expect(oneAddressVisit('/cafe')->getStatusCode())->toBe(404);
});

it('opens a page whose address was stored in another encoding', function (string $stored): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, $stored);

    // The form a browser sends for it.
    expect(oneAddressVisit('/caf%C3%A9')->getStatusCode())->toBe(200);
    expectMovesTo('/CAF%C3%89', '/caf%C3%A9');
    expect(oneAddressVisit('/cafe')->getStatusCode())->toBe(404);
})->with(['small hexadecimal digits' => ['/caf%c3%a9'], 'plain text' => ['/café']]);

it('cleans up slashes and spelling one after the other', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about/team');

    $first = oneAddressVisit('//About//Team/');

    expect($first->getStatusCode())->toBe(301)
        ->and($first->headers->get('Location'))->toBe(ONE_ADDRESS_HOST . '/About/Team');
    expectMovesTo('/About/Team', '/about/team');
});

it('leaves the home page where it is', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/');

    expect(oneAddressVisit('/')->getStatusCode())->toBe(200)
        ->and(oneAddressVisit('')->getStatusCode())->toBe(200)
        ->and(oneAddressVisit('//')->headers->get('Location'))->toBe(ONE_ADDRESS_HOST . '/');
});

it('answers a HEAD request like a GET request', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');

    expectMovesTo('/About-Us', '/about-us', 'HEAD');
    expectMovesTo('/about-us/', '/about-us', 'HEAD');
});

it('keeps the query as it was sent', function (string $typed): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');

    expectMovesTo($typed . '?b=2&a=1&a=%C3%A9&Name=Ada+L', '/about-us?b=2&a=1&a=%C3%A9&Name=Ada+L');
})->with(['/About-Us', '/about-us/']);

it('never leaves the site', function (string $typed): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');

    $location = oneAddressVisit($typed)->headers->get('Location');

    expect($location === null || str_starts_with($location, ONE_ADDRESS_HOST . '/'))->toBeTrue((string) $location);
})->with([
    '//elsewhere.test/', '//elsewhere.test//About-Us', '///elsewhere.test/', '/\\elsewhere.test/', '//elsewhere.test',
    '/%2F%2Felsewhere.test', '/%5Celsewhere.test/', '//user@elsewhere.test/', '/https://elsewhere.test/',
]);

it('keeps the case of the part a wildcard page reads', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/guides/*', ['slug' => UrlParamTypeEnum::String->value]);

    expect(oneAddressVisit('/guides/First-Steps')->getStatusCode())->toBe(200);
    expectMovesTo('/Guides/First-Steps', '/guides/First-Steps');
    expectMovesTo('/GUIDES/First-Steps?Page=Two', '/guides/First-Steps?Page=Two');
});

it("moves numbered pages of a list to the list's own address", function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/news', ['page' => UrlParamTypeEnum::Int->value]);

    expectMovesTo('/News/page/2', '/news/page/2');
});

it('prefers a page at another spelling to a wildcard page above it', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/guides/*', ['slug' => UrlParamTypeEnum::String->value]);
    oneAddressPage($site, $english, '/guides/first-steps');

    expectMovesTo('/guides/First-Steps', '/guides/first-steps');
});

it("keeps the language's own path", function (): void {
    [$site, $english, $french] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    oneAddressPage($site, $french, '/');
    oneAddressPage($site, $french, '/a-propos');

    expectMovesTo('/fr/A-Propos', '/fr/a-propos');
    expectMovesTo('/fr//a-propos/', '/fr/a-propos');
    expectMovesTo('/FR/a-propos', '/fr/a-propos');
    expectMovesTo('/FR', '/fr');
});

it('finds the page of the language a site falls back to', function (): void {
    [$site, $english] = oneAddressSite(frenchFallsBack: true);
    oneAddressPage($site, $english, '/about-us');

    expectMovesTo('/fr/About-Us', '/fr/about-us');
});

it('follows a stored redirect whatever the spelling, in one step', function (): void {
    [$site, $english] = oneAddressSite();
    $page = oneAddressPage($site, $english, '/about-us');
    PageUrl::factory()->site($site)->language($english)->page($page)->type(UrlTypeEnum::Redirect)->createOne([
        'url' => '/who-we-are', 'target_url' => '/about-us', 'is_manual' => false,
    ]);

    $response = oneAddressVisit('/Who-We-Are');

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe(ONE_ADDRESS_HOST . '/about-us');
});

it('prefers a page at another spelling to a redirect for the whole site', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    PageUrl::factory()->site($site)->language($english)->type(UrlTypeEnum::Redirect)->createOne([
        'url' => '/*', 'target_url' => 'https://elsewhere.test', 'is_manual' => true,
    ]);

    expectMovesTo('/About-Us', '/about-us');
});

it('does not move to a page that visitors cannot open', function (string $state): void {
    [$site, $english] = oneAddressSite();
    $page = oneAddressPage($site, $english, '/not-open-yet');

    match ($state) {
        'ended' => $page->forceFill(['visible_until' => now()->subDay()])->saveQuietly(),
        'scheduled' => $page->forceFill(['visible_from' => now()->addDay()])->saveQuietly(),
        'address switched off' => $page->pageUrls()->update(['status' => false]),
        default => null,
    };

    $own = oneAddressVisit('/not-open-yet');
    $other = oneAddressVisit('/Not-Open-Yet');

    expect($own->getStatusCode())->toBe(404)
        ->and($other->getStatusCode())->toBe(404)
        ->and($other->headers->get('Location'))->toBeNull();
})->with(['ended', 'scheduled', 'address switched off']);

it('says a deleted page is gone at its own address only', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/retired')->delete();

    expect(oneAddressVisit('/retired')->getStatusCode())->toBe(410)
        ->and(oneAddressVisit('/Retired')->getStatusCode())->toBe(404);
});

it('shows the page where it is when a route of its own asks for it', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    Route::middleware('capell-frontend')->get('/About-Us', fn (): string => 'answered by the route');

    expect(oneAddressVisit('/About-Us')->getContent())->toBe('answered by the route');
});

it('still answers not found for a path that no page uses', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');

    foreach (['/About-Them', '/About', '/About-Us/Team', '/*', '/%2A'] as $path) {
        expect(oneAddressVisit($path)->getStatusCode())->toBe(404, $path);
    }
});

it('reads a page at its own address without another query', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    $lookups = 0;
    DB::listen(function (QueryExecuted $query) use (&$lookups): void {
        $lookups += (int) str_contains(strtolower($query->sql), 'lower(');
    });

    expect(oneAddressVisit('/about-us')->getStatusCode())->toBe(200)
        ->and($lookups)->toBe(0);
});
