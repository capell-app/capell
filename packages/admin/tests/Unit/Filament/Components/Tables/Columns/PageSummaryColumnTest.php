<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Tables\Columns\Page\PageSummaryColumn;
use Capell\Core\Actions\Redirects\CreateAutomaticRedirectAction;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

it('uses the canonical page url when a superseded url is loaded first', function (): void {
    $site = Site::factory()
        ->withTranslations(siteDomainData: [
            'scheme' => 'https',
            'domain' => 'example.test',
            'path' => null,
        ])
        ->createOne();
    $page = Page::factory()
        ->site($site)
        ->withTranslations()
        ->createOne();
    $canonical = $page->pageUrls()
        ->whereNull('type')
        ->where('language_id', $site->language_id)
        ->firstOrFail();

    $canonical->update(['url' => '/current-summary-page']);

    expect(CreateAutomaticRedirectAction::run(
        $page,
        $page->site->language,
        '/old-summary-page',
        '/current-summary-page',
    ))->toBeTrue();

    $redirect = PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->where('url', '/old-summary-page')
        ->firstOrFail();

    $page
        ->setRelation('pageUrls', new Collection([$redirect, $canonical]))
        ->setRelation('pageUrl', $canonical);

    $html = PageSummaryColumn::make('name')
        ->record($page)
        ->formatState($page->name);

    expect($html)->toBeInstanceOf(HtmlString::class);
    assert($html instanceof HtmlString);

    expect($html->toHtml())
        ->toContain('href="https://example.test/current-summary-page"')
        ->not->toContain('/old-summary-page');
});

it('renders missing-url health when a page has no canonical page url', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    PageUrl::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->delete();

    expect($page->fresh()?->pageUrl)->toBeNull();

    $html = PageSummaryColumn::make('name')
        ->record($page)
        ->formatState($page->name);

    expect($html)->toBeInstanceOf(HtmlString::class);
    assert($html instanceof HtmlString);

    expect($html->toHtml())
        ->toContain(__('capell-admin::table.page_address_none'))
        ->not->toContain('<a href=');
});

it('shows no layout under the title of a healthy page', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Start your site Layout']);
    $page = Page::factory()->site(Site::factory()->withTranslations()->createOne())->layout($layout)->withTranslations()->createOne();

    $html = PageSummaryColumn::make('name')
        ->record($page)
        ->formatState($page->name);

    assert($html instanceof HtmlString);

    expect($html->toHtml())
        ->not->toContain('Start your site Layout')
        ->not->toContain('data-page-summary-health');
});

it('warns under the title when a page has no active url', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->pageUrls()->update(['status' => false]);

    $html = PageSummaryColumn::make('name')
        ->record($page->unsetRelations())
        ->formatState($page->name);

    assert($html instanceof HtmlString);

    expect($html->toHtml())
        ->toContain('data-page-summary-health')
        ->toContain(__('capell-admin::table.page_address_off'));
});

it('warns under the title when some urls of a page are disabled', function (): void {
    $page = Page::factory()->site(Site::factory()->withTranslations()->createOne())->withTranslations()->createOne();
    PageUrl::factory()
        ->page($page)
        ->site($page->site)
        ->language($page->site->language)
        ->createOne(['url' => '/old-address', 'status' => false]);

    $html = PageSummaryColumn::make('name')
        ->record($page->unsetRelations())
        ->formatState($page->name);

    assert($html instanceof HtmlString);

    expect($html->toHtml())
        ->toContain('data-page-summary-health')
        ->toContain(e(trans_choice('capell-admin::table.page_availability_some_urls_disabled', 1, ['count' => 1])));
});
