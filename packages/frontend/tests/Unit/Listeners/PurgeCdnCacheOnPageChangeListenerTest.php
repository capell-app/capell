<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Listeners\PurgeCdnCacheOnPageChangeListener;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Illuminate\Support\Facades\Event;

it('stops serving stored page render data when a page url changes', function (): void {
    config()->set('cache.default', 'array');

    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $translation = $page->translations->first();
    $language = Language::query()->findOrFail((int) $translation->language_id);
    $pageUrl = PageUrl::factory()
        ->page($page)
        ->site($page->site)
        ->language($language)
        ->state(['url' => '/before'])
        ->createOne();
    $cache = resolve(PublicPageRenderDataCache::class);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $page->site,
        language: $page->languages->firstOrFail(),
        layout: null,
        theme: null,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
    $before = $cache->keyForContext($context);

    resolve(PurgeCdnCacheOnPageChangeListener::class)->handlePageUrlChanged(new PageUrlChanged(
        page_url_id: $pageUrl->id,
        page_id: $page->id,
        site_id: $page->site_id,
        language_id: $language->id,
        old_url: '/before',
        new_url: '/after',
    ));

    expect($before)->toBeString()
        ->and($cache->keyForContext($context))->toBeString()->not->toBe($before);
});

it('adds site and language keys when a page surrogate key is invalidated', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = $page->languages->firstOrFail();
    $receivedKeys = [];

    Event::listen(
        FrontendSurrogateKeysInvalidated::class,
        static function (FrontendSurrogateKeysInvalidated $event) use (&$receivedKeys): void {
            $receivedKeys = $event->surrogateKeys;
        },
    );

    event(new FrontendSurrogateKeysInvalidated(['page-' . $page->id]));

    expect($receivedKeys)
        ->toContain('page-' . $page->id)
        ->toContain('site-' . $page->site_id)
        ->toContain('lang-' . $language->code);
});
