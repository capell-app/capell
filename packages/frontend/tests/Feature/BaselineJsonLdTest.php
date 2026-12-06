<?php

declare(strict_types=1);

use Capell\Core\Enums\PropertyType;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** @return list<array<string, mixed>> */
function propertyJsonLdGraph(string $html): array
{
    preg_match('~<script\s+type="application/ld\+json"\s+data-capell-agent-schema\s*>(.*?)</script>~s', $html, $matches);
    $data = json_decode($matches[1] ?? '', true, flags: JSON_THROW_ON_ERROR);

    expect($data)->toBeArray();

    return $data['@graph'];
}

/** A nested page whose property set gives it a schema.org value, so it renders a property-driven graph. */
function nestedPageWithSchemaProperty(string $setKey, string $definitionKey, string $semantic, string $value): Page
{
    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $page = Page::factory()->site($site)->withTranslations(data: ['title' => 'Field guide'], slug: 'field-guide')->published()->createOne(['parent_id' => $home->id, 'meta' => null]);

    $set = PropertySet::query()->where('key', $setKey)->first() ?? PropertySet::factory()->create(['key' => $setKey]);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $set->id]);
    $definition = PropertyDefinition::query()->where('property_set_id', $set->id)->where('key', $definitionKey)->first()
        ?? PropertyDefinition::factory()->create(['property_set_id' => $set->id, 'key' => $definitionKey, 'type' => PropertyType::Text]);
    $definition->forceFill(['semantic' => $semantic, 'agent_visible' => true])->save();
    PagePropertyValue::factory()->create([
        'page_id' => $page->id, 'site_id' => $site->id, 'property_definition_id' => $definition->id, 'value_text' => $value,
    ]);

    return $page;
}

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
        ->and($byType['BreadcrumbList']['itemListElement'][1]['item'])->toBe($guidesUrl)
        ->and($byType['WebPage']['@id'])->toBe($childUrl . '#webpage')
        ->and($byType['WebPage'])->not->toHaveKey('mainEntity');
});

it('reads the blueprint a nested page shares with its ancestors once while building its breadcrumb trail', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $guides = Page::factory()->site($site)->withTranslations(data: ['title' => 'Guides'], slug: 'guides')->published()->createOne(['parent_id' => $home->id, 'meta' => null, 'blueprint_id' => $home->blueprint_id]);
    $child = Page::factory()->site($site)->withTranslations(data: ['title' => 'Getting started'], slug: 'getting-started')->published()->createOne(['parent_id' => $guides->id, 'meta' => null, 'blueprint_id' => $home->blueprint_id]);
    $childUrl = $child->pageUrls()->whereNull('type')->firstOrFail()->full_url;

    // Count reads of the shared blueprint while the page renders, not in work that runs after the response.
    // Identifier quotes differ between database drivers, so they are removed before matching.
    $blueprintReads = 0;
    $rendering = true;
    Event::listen(RequestHandled::class, static function () use (&$rendering): void {
        $rendering = false;
    });
    DB::listen(static function (QueryExecuted $query) use (&$blueprintReads, &$rendering, $child): void {
        if ($rendering
            && preg_match('/^select \* from blueprints where blueprints\.id in \(([^)]*)\)/', str_replace(['"', '`'], '', $query->sql), $ids) === 1
            && in_array((string) $child->blueprint_id, array_map(trim(...), explode(',', $ids[1])), true)) {
            $blueprintReads++;
        }
    });

    $graph = baselineJsonLdGraph($this->get($childUrl)->assertOk()->getContent());
    $breadcrumb = collect($graph)->firstWhere('@type', 'BreadcrumbList');

    expect($blueprintReads)->toBe(1)
        ->and(array_column($breadcrumb['itemListElement'] ?? [], 'name'))->toBe(['Home', 'Guides', 'Getting started']);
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

it('keeps the WebPage and breadcrumb trail on a page with property values and names its property entity as the main entity', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $page = nestedPageWithSchemaProperty('content.article', 'author', 'schema:author', 'Ada Lovelace');
    $url = $page->pageUrls()->whereNull('type')->firstOrFail()->full_url;

    $html = $this->get($url)->assertOk()->getContent();
    /** @var array<string, array<string, mixed>> $baseline */
    $baseline = collect(baselineJsonLdGraph($html))->keyBy('@type')->all();
    $article = collect(propertyJsonLdGraph($html))->firstWhere('@type', 'Article') ?? [];

    expect($article['author'] ?? null)->toBe('Ada Lovelace')
        ->and(array_keys($baseline))->toContain('WebSite', 'WebPage', 'BreadcrumbList')
        ->and($article['@id'] ?? null)->toBe($url)
        ->and($baseline['WebPage']['mainEntity'] ?? null)->toBe(['@id' => $url])
        ->and($baseline['WebPage']['@id'])->toBe($url . '#webpage')
        ->and($baseline['WebPage']['breadcrumb'])->toBe(['@id' => $baseline['BreadcrumbList']['@id']])
        ->and(array_column($baseline['BreadcrumbList']['itemListElement'], 'name'))->toBe(['Home', 'Field guide']);
});

it('leaves a property-driven graph that describes the page itself as its own node', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $page = nestedPageWithSchemaProperty('catalogue.details', 'summary', 'schema:abstract', 'A short guide to the field.');
    $url = $page->pageUrls()->whereNull('type')->firstOrFail()->full_url;

    $html = $this->get($url)->assertOk()->getContent();
    /** @var array<string, array<string, mixed>> $baseline */
    $baseline = collect(baselineJsonLdGraph($html))->keyBy('@type')->all();
    $described = collect(propertyJsonLdGraph($html))->firstWhere('@type', 'WebPage') ?? [];

    expect($described['abstract'] ?? null)->toBe('A short guide to the field.')
        ->and($described['@id'] ?? null)->toBe($url)
        ->and($baseline['WebPage']['@id'])->toBe($url . '#webpage')
        ->and($baseline['WebPage'])->not->toHaveKey('mainEntity')
        ->and($baseline['WebPage']['breadcrumb'])->toBe(['@id' => $baseline['BreadcrumbList']['@id']]);
});

it('does not name a property entity as the main entity of a page whose canonical URL is elsewhere', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $page = nestedPageWithSchemaProperty('content.article', 'author', 'schema:author', 'Ada Lovelace');
    $page->forceFill(['meta' => ['canonical_url' => 'http://localhost/guides/field-guide']])->save();
    $url = $page->pageUrls()->whereNull('type')->firstOrFail()->full_url;

    $html = $this->get($url)->assertOk()->getContent();
    /** @var array<string, array<string, mixed>> $baseline */
    $baseline = collect(baselineJsonLdGraph($html))->keyBy('@type')->all();
    $article = collect(propertyJsonLdGraph($html))->firstWhere('@type', 'Article') ?? [];

    expect($article['@id'] ?? null)->toBe($url)
        ->and($baseline['WebPage']['@id'])->toBe('http://localhost/guides/field-guide#webpage')
        ->and($baseline['WebPage'])->not->toHaveKey('mainEntity');
});
