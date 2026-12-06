<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Support\Facades\Cache;

/** @return list<array<string, mixed>> */
function baselineJsonLdGraph(string $html): array
{
    preg_match('~<head>.*?<script\s+type="application/ld\+json"\s*>(.*?)</script>~s', $html, $matches);
    $data = json_decode($matches[1] ?? '', true, flags: JSON_THROW_ON_ERROR);

    expect($data)->toBeArray()->and($data['@context'] ?? null)->toBe('https://schema.org');

    return $data['@graph'];
}

it('describes a nested page with no property values as a WebPage inside the site with its breadcrumb trail', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $guides = Page::factory()->site($site)->withTranslations(data: ['title' => 'Guides'], slug: 'guides')->published()->createOne(['parent_id' => $home->id, 'meta' => null]);
    $child = Page::factory()->site($site)->withTranslations(data: ['title' => 'Getting started'], slug: 'getting-started')->published()->createOne(['parent_id' => $guides->id, 'meta' => null]);
    $domain = $site->siteDomains->firstOrFail();
    $guidesUrl = $guides->pageUrls()->whereNull('type')->firstOrFail()->full_url;
    $childUrl = $child->pageUrls()->whereNull('type')->firstOrFail()->full_url;

    $graph = baselineJsonLdGraph($this->get($childUrl)->assertOk()->getContent());
    /** @var array<string, array<string, mixed>> $byType */
    $byType = collect($graph)->keyBy('@type')->all();

    expect(array_keys($byType))->toContain('WebSite', 'WebPage', 'BreadcrumbList')
        ->and($byType['WebSite']['url'])->toBe($domain->full_url . '/')
        ->and($byType['WebPage']['url'])->toBe($childUrl)
        ->and($byType['WebPage']['isPartOf'])->toBe(['@id' => $byType['WebSite']['@id']])
        ->and($byType['WebPage']['breadcrumb'])->toBe(['@id' => $byType['BreadcrumbList']['@id']])
        ->and(array_column($byType['BreadcrumbList']['itemListElement'], 'name'))->toBe(['Home', 'Guides', 'Getting started'])
        ->and(array_column($byType['BreadcrumbList']['itemListElement'], 'position'))->toBe([1, 2, 3])
        ->and($byType['BreadcrumbList']['itemListElement'][1]['item'])->toBe($guidesUrl);
});

it('gives a top-level page no breadcrumb trail', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $domain = $site->siteDomains->firstOrFail();

    $types = array_column(baselineJsonLdGraph($this->get($domain->full_url)->assertOk()->getContent()), '@type');

    expect($types)->toContain('WebSite', 'WebPage')->not->toContain('BreadcrumbList');
});
