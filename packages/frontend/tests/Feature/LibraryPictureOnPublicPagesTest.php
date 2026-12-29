<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Frontend\Actions\ResolveHeadImageUrlAction;
use Capell\Frontend\Actions\ResolvePublicMediaAltTextAction;
use Capell\Frontend\Support\Bootstrap\FrontendEventBootstrapper;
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

it('shows a change of the picture in the library on a page that was stored before', function (Closure $change, ?string $words): void {
    // A package sets its library before the application has started, and Core looks for it then.
    resolve(FrontendEventBootstrapper::class)->refresh();
    expect(($this->served)()->image?->getCustomProperty('alt'))->toBe('The lighthouse at dusk');

    $change($this->picture);
    // The next visitor is another request.
    CapellCore::flushLocalCache();

    expect(($this->served)()->image?->getCustomProperty('alt'))->toBe($words);
})->with([
    'other words' => [static fn (LibraryPicture $picture): bool => $picture->update(['alt' => 'The lighthouse at noon']), 'The lighthouse at noon'],
    'made private' => [static fn (LibraryPicture $picture): bool => $picture->update(['visibility' => 'private']), null],
    'removed' => [static fn (LibraryPicture $picture): ?bool => $picture->delete(), null],
]);
