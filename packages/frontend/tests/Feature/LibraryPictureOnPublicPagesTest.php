<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Frontend\Actions\ResolveHeadImageUrlAction;
use Capell\Frontend\Actions\ResolvePublicMediaAltTextAction;
use Capell\Frontend\Support\Cache\PageModelCache;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);
    Cache::flush();
    LibraryPicture::install();
    $this->language = Language::factory()->createOne();
    $this->site = Site::factory()->language($this->language)->withTranslations($this->language)->createOne();
    $this->picture = LibraryPicture::query()->create(['path' => 'lighthouse.jpg', 'alt' => 'The lighthouse at dusk'])->refresh();
    $this->page = Page::factory()->site($this->site)->published()->withTranslations($this->language)
        ->createOne(['meta' => ['image_source' => ['type' => 'media'], 'image_id' => $this->picture->id]]);
    $this->served = function (): Page {
        $page = resolve(PageModelCache::class)->get(Page::class, $this->page->id, $this->site, $this->language);
        throw_unless($page instanceof Page, RuntimeException::class, 'Visitors do not get the page.');

        return $page;
    };
});

it('shares the page with the picture chosen from the library', function (): void {
    expect(ResolveHeadImageUrlAction::run(($this->served)(), $this->site))->toContain('lighthouse.jpg')
        // The second visitor gets the stored page.
        ->and(ResolveHeadImageUrlAction::run(($this->served)(), $this->site))->toContain('lighthouse.jpg');
});

it('reads out the text of a library picture and not the title or the file name', function (): void {
    $image = ($this->served)()->image;

    expect(ResolvePublicMediaAltTextAction::run($image, 'Title of the page'))->toBe('The lighthouse at dusk')
        ->and(Blade::render('<x-capell::media :media="$image" />', ['image' => $image]))->toContain('alt="The lighthouse at dusk"');

    $this->picture->update(['alt' => null]);

    expect(ResolvePublicMediaAltTextAction::run($this->page->refresh()->image, 'Title of the page'))->toBe('Title of the page');
});
