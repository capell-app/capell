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
use Capell\Core\Support\Url\PageUrlSpelling;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Middleware\TrustProxies;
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

/** Where a browser goes next: a path in the answer is read against the address it asked for. */
function oneAddressLocation(Response $response): ?string
{
    $location = $response->headers->get('Location');

    return $location !== null && preg_match('~^/(?![/\\\\])~', $location) === 1 ? ONE_ADDRESS_HOST . $location : $location;
}

/** How often the page's own address was looked for beyond the address asked for. */
function oneAddressLookups(string $path): int
{
    $lookups = 0;
    DB::listen(function (QueryExecuted $query) use (&$lookups): void {
        // The columns FindOwnPageAddressAction reads; every database quotes them its own way.
        $lookups += preg_match('/^select \W?id\W?, \W?site_id\W?, \W?language_id\W?, \W?url\W?, \W?type\W?, \W?status\W? from \W?page_urls/i', $query->sql);
    });

    expect(oneAddressVisit($path)->getStatusCode())->toBe(200, $path);

    return $lookups;
}

function expectMovesTo(string $path, string $address, string $method = 'GET'): void
{
    $response = oneAddressVisit($path, $method);

    expect($response->getStatusCode())->toBe(301, $path)
        ->and(oneAddressLocation($response))->toBe(ONE_ADDRESS_HOST . $address, $path)
        // Kept for an hour, by the visitor's browser only.
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=3600')->toContain('private');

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
    'an accent on one of two letters' => ['/creme/brulee', '/cr%C3%A8me/br%C3%BBl%C3%A9e'],
    'letters of another script, encoded in small digits' => ['/%E6%97%A5%E6%9C%AC', '/%e6%97%a5%e6%9c%ac'],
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
        ->and(oneAddressLocation($first))->toBe(ONE_ADDRESS_HOST . '/About/Team');
    expectMovesTo('/About/Team', '/about/team');
});

it('leaves the home page where it is', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/');

    expect(oneAddressVisit('/')->getStatusCode())->toBe(200)
        ->and(oneAddressVisit('')->getStatusCode())->toBe(200)
        ->and(oneAddressLocation(oneAddressVisit('//')))->toBe(ONE_ADDRESS_HOST . '/');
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

    $location = oneAddressLocation(oneAddressVisit($typed));

    expect($location === null || str_starts_with($location, ONE_ADDRESS_HOST . '/'))->toBeTrue((string) $location);
})->with([
    '//elsewhere.test/', '//elsewhere.test//About-Us', '///elsewhere.test/', '/\\elsewhere.test/', '//elsewhere.test',
    '/%2F%2Felsewhere.test', '/%5Celsewhere.test/', '//user@elsewhere.test/', '/https://elsewhere.test/',
]);

it('repeats no host or prefix that a request brings along', function (array $headers): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    TrustProxies::at('*');

    try {
        $request = Request::create(ONE_ADDRESS_HOST . '/about-us/', server: ['REMOTE_ADDR' => '10.0.0.1', ...$headers]);
        $location = (string) resolve(Kernel::class)->handle($request)->headers->get('Location');
    } finally {
        TrustProxies::flushState();
        Request::setTrustedProxies([], -1);
    }

    expect($location)->not->toBe('')
        ->and($location)->toMatch('~^/(?![/\\\\])~')
        ->and(parse_url($location, PHP_URL_HOST))->toBeNull();
})->with([
    'host' => [['HTTP_X_FORWARDED_HOST' => 'elsewhere.test']],
    'prefix' => [['HTTP_X_FORWARDED_PREFIX' => '//elsewhere.test']],
]);

it('lets a site keep the slashes its web server adds', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    config(['capell-frontend.redirect_extra_slashes' => false]);

    expect(oneAddressVisit('/about-us/')->getStatusCode())->toBe(200)
        ->and(oneAddressVisit('/about-us')->getStatusCode())->toBe(200);
});

it('leaves doubled slashes that a route of its own reads as a value', function (): void {
    oneAddressSite();
    Route::middleware('capell-frontend')->get('/preview-of/{address}', fn (string $address): string => $address)->where('address', '.*');
    Route::middleware('capell-frontend')->get('/plain-route', fn (): string => 'plain');

    expect(oneAddressVisit('/preview-of/https://example.com/a')->getContent())->toBe('https://example.com/a')
        ->and(oneAddressLocation(oneAddressVisit('/plain-route/')))->toBe(ONE_ADDRESS_HOST . '/plain-route');
});

it('never takes letters of another script for other letters, or for none', function (string $typed): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/');
    oneAddressPage($site, $english, '/about-us');
    oneAddressPage($site, $english, '/o-nas');

    expect(oneAddressVisit($typed)->getStatusCode())->toBe(404, $typed);
})->with([
    'Japanese' => ['/%E6%97%A5%E6%9C%AC%E8%AA%9E'],
    'Japanese above a page' => ['/%E6%97%A5%E6%9C%AC%E8%AA%9E/about-us'],
    'an emoji at the end' => ['/about-us%F0%9F%98%80'],
    'Cyrillic' => ['/%D0%BE-%D0%BD%D0%B0%D1%81'],
]);

it('says a deleted page with an address in another script is gone', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/');
    oneAddressPage($site, $english, '/%E4%BD%A0%E5%A5%BD')->delete();

    expect(oneAddressVisit('/%E4%BD%A0%E5%A5%BD')->getStatusCode())->toBe(410);
});

it('finds an address that was stored as plain text with accented capitals', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/École-Été');

    expectMovesTo('/%C3%A9cole-%C3%A9t%C3%A9', '/%C3%89cole-%C3%89t%C3%A9');
});

it('gives the part a wildcard page reads one encoding', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/guides/*', ['slug' => UrlParamTypeEnum::String->value]);

    expectMovesTo('/guides/%46irst-Steps', '/guides/First-Steps');
    expectMovesTo('/guides/First-Steps%20', '/guides/First-Steps');
    expectMovesTo('/guides/caf%c3%a9', '/guides/caf%C3%A9');
});

it('leaves a path to the wildcard page when the page at another spelling is not open yet', function (): void {
    [$site, $english] = oneAddressSite();
    oneAddressPage($site, $english, '/guides/*', ['slug' => UrlParamTypeEnum::String->value]);
    oneAddressPage($site, $english, '/guides/later')->forceFill(['visible_from' => now()->addDay()])->saveQuietly();

    expect(oneAddressVisit('/guides/Later')->getStatusCode())->toBe(200);
});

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

it('never moves in circles below a language path with an accent', function (): void {
    [$site, $english, $french] = oneAddressSite();
    oneAddressPage($site, $english, '/about-us');
    oneAddressPage($site, $french, '/a-propos');
    $site->siteDomains()->where('language_id', $french->id)->sole()->update(['path' => '/français']);

    foreach (['/fran%C3%A7ais/a-propos', '/FRAN%C3%87AIS/a-propos'] as $path) {
        expect(oneAddressVisit($path)->headers->get('Location'))->toBeNull($path);
    }
});

it('finds a language path below the path of the site', function (): void {
    [$site, $english, $french] = oneAddressSite();
    oneAddressPage($site, $french, '/a-propos');
    $site->siteDomains()->where('language_id', $english->id)->sole()->update(['path' => '/shop']);
    $site->siteDomains()->where('language_id', $french->id)->sole()->update(['path' => '/shop/fr']);

    expectMovesTo('/shop/FR/a-propos', '/shop/fr/a-propos');
});

it("keeps the language's path for an address that ends in a colon and a number", function (): void {
    [$site, , $french] = oneAddressSite();
    oneAddressPage($site, $french, '/lire/psalm:23');

    expectMovesTo('/fr/Lire/psalm:23', '/fr/lire/psalm:23');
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

it('takes no stored redirect that leads back to the path asked for', function (string $from, string $to, string $state, int $status): void {
    [$site, $english] = oneAddressSite();
    $page = $state === 'list'
        ? oneAddressPage($site, $english, '/topics/*', ['slug' => UrlParamTypeEnum::String->value])
        : oneAddressPage($site, $english, $to);
    match ($state) {
        'deleted' => $page->delete(),
        'switched off' => $page->pageUrls()->where('url', $to)->update(['status' => false]),
        default => null,
    };

    // Written by the owner, so it belongs to no page. As an import leaves it: on MySQL an
    // address that differs only in letter case cannot be added on the screen.
    PageUrl::withoutEvents(static fn (): PageUrl => PageUrl::factory()->site($site)->language($english)->type(UrlTypeEnum::Redirect)->createOne([
        'url' => $from,
        'target_url' => $to,
        'status_code' => 301,
        'is_manual' => true,
    ]));

    expect(oneAddressVisit($to)->getStatusCode())->toBe($status)
        ->and(oneAddressVisit($to . '?page=2')->getStatusCode())->toBe($status);

    if ($state === 'list' && PageUrlSpelling::encoded($from) !== $to) {
        // The redirect itself still works.
        expect(oneAddressLocation(oneAddressVisit($from)))->toBe(ONE_ADDRESS_HOST . $to);
    }
})->with([
    'an item of a list page' => ['/topics/Laravel', '/topics/laravel', 'list', 200],
    'an item with an accent' => ['/topics/cafe', '/topics/caf%C3%A9', 'list', 200],
    'an item written without its encoding' => ['/topics/café', '/topics/caf%C3%A9', 'list', 200],
    'a deleted page' => ['/Topics', '/topics', 'deleted', 410],
    'an address that is switched off' => ['/Topics', '/topics', 'switched off', 404],
]);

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

it('looks for another spelling only when no page has exactly the address asked for', function (): void {
    [$site, $english] = oneAddressSite(frenchFallsBack: true);
    oneAddressPage($site, $english, '/about-us');
    oneAddressPage($site, $english, '/guides/*', ['slug' => UrlParamTypeEnum::String->value]);

    expect(oneAddressLookups('/about-us'))->toBe(0)
        // One query: a page may have this very address in another spelling, or in the first language only.
        ->and(oneAddressLookups('/guides/First-Steps'))->toBe(1)
        ->and(oneAddressLookups('/fr/about-us'))->toBe(1);
});
