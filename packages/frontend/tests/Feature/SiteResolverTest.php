<?php

declare(strict_types=1);

use Capell\Core\Exceptions\SiteDomainNotFoundException;
use Capell\Core\Exceptions\UrlSiteDomainNotFoundException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Support\Loader\SiteResolver;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

it('resolves site, language, sitedomain, and url', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->hasTranslations(['language_id' => $language->id])->create();
    $siteDomain = SiteDomain::factory()->createOne(['site_id' => $site->id, 'language_id' => $language->id]);
    $sites = Site::query()->get();
    $url = '/foo/bar';

    // Simulate a real URL that matches the created SiteDomain
    $fullUrl = $siteDomain->full_url . $url;

    [$resolvedSite, $resolvedLanguage, $resolvedSiteDomain, $normalizedUrl] = SiteResolver::resolve($fullUrl, $sites);

    expect($resolvedSite->id)->toBe($site->id)
        ->and($resolvedLanguage->id)->toBe($language->id)
        ->and($resolvedSiteDomain->id)->toBe($siteDomain->id)
        ->and($normalizedUrl)->toBe($url);
});

it('resolves a null domain using the request host and matching scheme path', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->hasTranslations(['language_id' => $language->id])->create();
    $siteDomain = SiteDomain::factory()->createOne([
        'site_id' => $site->id,
        'language_id' => $language->id,
        'domain' => null,
        'scheme' => 'https',
        'path' => '/tenant',
    ]);
    $sites = Site::query()->with('siteDomains', 'translations')->get();

    [$resolvedSite, $resolvedLanguage, $resolvedSiteDomain, $normalizedUrl] = SiteResolver::resolve(
        'https://customer.example.test/tenant/about',
        $sites,
    );

    expect($resolvedSite->id)->toBe($site->id)
        ->and($resolvedLanguage->id)->toBe($language->id)
        ->and($resolvedSiteDomain->id)->toBe($siteDomain->id)
        ->and($resolvedSiteDomain->domain)->toBe('customer.example.test')
        ->and($normalizedUrl)->toBe('/about');
});

it('throws SiteDomainNotFoundException if sites collection is empty', function (): void {
    $sites = new Collection;
    expect(fn (): array => SiteResolver::resolve('https://example.com', $sites))
        ->toThrow(SiteDomainNotFoundException::class, 'No sites are configured.');
});

it('throws if no siteDomain found', function (): void {
    Language::factory()->createOne();
    Site::factory()->createOne();
    $sites = Site::query()->get();
    $url = '/not-matching';
    $fullUrl = 'https://not-a-real-domain.com' . $url;

    expect(fn (): array => SiteResolver::resolve($fullUrl, $sites))
        ->toThrow(UrlSiteDomainNotFoundException::class);
});

it('throws if no translation found', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->createOne();
    $siteDomain = SiteDomain::factory()->createOne(['site_id' => $site->id, 'language_id' => $language->id]);
    $sites = Site::query()->get();
    $url = '/foo';
    $fullUrl = $siteDomain->full_url . $url;

    // Remove all translations from the site
    $site->translations()->delete();

    expect(fn (): array => SiteResolver::resolve($fullUrl, $sites))
        ->toThrow(Exception::class, 'No translation found');
});

it('logs a site that cannot be loaded once per site and language per cache window while every resolve still throws', function (): void {
    // Bug caught: every beacon request on a misconfigured site wrote its own log line.
    $language = Language::factory()->createOne();
    $site = Site::factory()->hasTranslations(['language_id' => $language->id])->create();
    $siteDomain = SiteDomain::factory()->createOne(['site_id' => $site->id, 'language_id' => $language->id]);
    $otherLanguage = Language::factory()->createOne();
    $otherSite = Site::factory()->hasTranslations(['language_id' => $otherLanguage->id])->create();
    $otherDomain = SiteDomain::factory()->createOne(['site_id' => $otherSite->id, 'language_id' => $otherLanguage->id]);
    $sites = Site::query()->with(['siteDomains.language', 'translations'])->get();

    CapellCore::partialMock()->shouldReceive('rememberCache')->andReturnNull();

    $logged = [];
    Event::listen(function (MessageLogged $line) use (&$logged): void {
        $logged[] = [$line->level, $line->context['site_id'] ?? null, $line->context['language_id'] ?? null];
    });

    foreach ([$siteDomain, $siteDomain, $siteDomain, $otherDomain, $otherDomain] as $domain) {
        expect(fn (): array => SiteResolver::resolve($domain->full_url . '/foo', $sites))
            ->toThrow(UrlSiteDomainNotFoundException::class);
    }

    expect($logged)->toBe([
        ['error', $site->id, $language->id],
        ['error', $otherSite->id, $otherLanguage->id],
    ]);
});
