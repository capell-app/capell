<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Http\Controllers\LanguagePreferenceController;
use Capell\Frontend\Support\Locale\AcceptLanguageMatcher;
use Capell\Frontend\Support\Locale\VisitorLanguageCookie;
use Illuminate\Http\Request;

it('records a valid explicit language and redirects to the request origin', function (): void {
    $request = Request::create('https://example.test/preferences', Symfony\Component\HttpFoundation\Request::METHOD_GET, ['language' => 'PT_br']);

    $response = (new LanguagePreferenceController(
        new VisitorLanguageCookie,
        new AcceptLanguageMatcher,
    ))($request);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getTargetUrl())->toBe('https://example.test/')
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->getCookies()[0]->getName())->toBe(VisitorLanguageCookie::NAME)
        ->and($response->headers->getCookies()[0]->getValue())->toBe('pt-br');
});

it('falls back safely when the target is absent or the language is invalid', function (): void {
    $request = Request::create('https://example.test/preferences', Symfony\Component\HttpFoundation\Request::METHOD_GET, ['to' => 'https://other.test/path', 'language' => '***']);

    $response = (new LanguagePreferenceController(
        new VisitorLanguageCookie,
        new AcceptLanguageMatcher,
    ))($request);

    expect($response->getTargetUrl())->toBe('https://example.test/')
        ->and($response->headers->getCookies())->toBe([]);
});

/** Where the browser is sent after a language link with this target is pressed on the given host. */
function languageLinkLeadsTo(string $to, string $pressedOn = 'https://example.test'): string
{
    $request = Request::create($pressedOn . '/_capell/language-preference', Symfony\Component\HttpFoundation\Request::METHOD_GET, ['to' => $to, 'language' => 'de']);

    return (new LanguagePreferenceController(
        new VisitorLanguageCookie,
        new AcceptLanguageMatcher,
    ))($request)->getTargetUrl();
}

/** A site with one address per language; null is a site saved as "use host domain". */
function siteAnsweringOn(?string ...$hosts): Site
{
    $site = Site::factory()->create();

    foreach ($hosts as $host) {
        SiteDomain::factory()
            ->enabled()
            ->site($site)
            ->language(Language::factory()->create())
            ->state(['domain' => $host, 'scheme' => 'https', 'path' => null])
            ->create();
    }

    return $site;
}

dataset('other targets', [
    ['https://other.test/prize'],
    ['https://other.test\\@example.test/'],
    ['https://other.test\\.example.test/'],
    ['https:\\\\other.test/'],
    ["https://other.test\t@example.test/"],
    ["ht\ntps://other.test/"],
    ["https://example.test/\r\nLocation: https://other.test/"],
    ["https://other.test\0@example.test/"],
    [' https://other.test/'],
    ['//other.test/'],
    ['///other.test/'],
    ['https:///other.test/'],
    ['https:/other.test/'],
    ['https:other.test/'],
    ['/\\other.test/'],
    ['https%3A%2F%2Fother.test%2F'],
    ['https://other.test%5C@example.test/'],
    ['https://example.test%2F@other.test/'],
    ['https://example.test@other.test/'],
    ['https://example.test:443@other.test/'],
    ['https://other.test@example.test/'],
    ['https://other.test#@example.test/'],
    ['https://other.test?@example.test/'],
    ['https://example.test.other.test/'],
    ['https://notexample.test/'],
    ['https://example.test:8443/'],
    ['https://example.test:443:80/'],
    ['https://[::1]/'],
    ['https://[::1]@example.test/'],
    ['https://2130706433/'],
    ['HTTPS://OTHER.TEST/'],
    ['https://bücher.test/'],
    ['https://ехample.test/'],
    ['javascript://example.test/%0aalert(1)'],
    ['data:text/html,example.test'],
]);

it('leads only to addresses of the site itself', function (string $to): void {
    siteAnsweringOn('example.test');

    expect(languageLinkLeadsTo($to))->toBe('https://example.test/');
})->with('other targets');

it('leads only to addresses of the site itself when it uses the host domain', function (string $to): void {
    config()->set('app.url', 'https://example.test');
    siteAnsweringOn(null);

    expect(languageLinkLeadsTo($to))->toBe('https://example.test/');
})->with('other targets');

it('leads to a page of the site itself', function (string $to, string $expected): void {
    siteAnsweringOn('example.test');

    expect(languageLinkLeadsTo($to))->toBe($expected);
})->with([
    'page with a query and a place on it' => ['https://example.test/de/kontakt?from=menu#form', 'https://example.test/de/kontakt?from=menu#form'],
    'non-Latin page' => ['https://example.test/ру/контакты/', 'https://example.test/ру/контакты/'],
    'page that carries another address' => ['https://example.test/de?next=https://other.test/&path=%5C', 'https://example.test/de?next=https://other.test/&path=%5C'],
    'upper case' => ['HTTPS://EXAMPLE.test/De', 'https://example.test/De'],
    'the usual port named' => ['https://example.test:443/de', 'https://example.test/de'],
]);

it('leads to the other domain of the site itself and back', function (): void {
    siteAnsweringOn('example.test', 'example-de.test');

    expect(languageLinkLeadsTo('https://example-de.test/kontakt'))->toBe('https://example-de.test/kontakt')
        ->and(languageLinkLeadsTo('https://example.test/contact', 'https://example-de.test'))->toBe('https://example.test/contact');
});

it('leads from the host domain to the other domain of the site itself and back', function (): void {
    config()->set('app.url', 'https://example.test');
    siteAnsweringOn(null, 'example-de.test');

    expect(languageLinkLeadsTo('https://example-de.test/kontakt'))->toBe('https://example-de.test/kontakt')
        ->and(languageLinkLeadsTo('https://example.test/contact', 'https://example-de.test'))->toBe('https://example.test/contact');
});

it('stays on the host the visitor used when the site uses the host domain', function (): void {
    config()->set('app.url', 'https://example.test');
    siteAnsweringOn(null);

    expect(languageLinkLeadsTo('https://www.example.test/de', 'https://www.example.test'))->toBe('https://www.example.test/de');
});

it('leads only to addresses of the site itself when the installation has more sites', function (): void {
    siteAnsweringOn('example.test');
    siteAnsweringOn('neighbour.test');

    expect(languageLinkLeadsTo('https://neighbour.test/'))->toBe('https://example.test/');
});
