<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplaceMediaFileAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\ResolveHeadImageUrlAction;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\PageModelCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\FileManipulator;

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false, 'filesystems.disks.public.visibility' => 'public']);
    Cache::flush();
    Storage::fake('public');
    $this->language = Language::factory()->createOne();
    $this->german = Language::factory()->createOne();
    $this->site = Site::factory()->language($this->language)->withTranslations($this->language)->createOne();
});

function keepForVisitors(Site $site): Media
{
    $added = $site->addMedia(UploadedFile::fake()->image('harbour.png', 900, 600))->toMediaCollection('uploads', 'public');

    return Media::query()->whereKey($added->getKey())->firstOrFail();
}

function pageWithPicture(Media $picture): Page
{
    $page = Page::factory()->site(test()->site)->published()->withTranslations(test()->language)
        ->createOne(['meta' => ['image_source' => ['type' => 'media'], 'image_media_id' => $picture->id]]);
    defer()->invoke();

    return $page;
}

/** What the next visitor gets, from the stored page when there is one. */
function storedVisit(Page $page): Page
{
    CapellCore::flushLocalCache();
    $served = resolve(PageModelCache::class)->get(Page::class, $page->id, test()->site, test()->language);

    return $served instanceof Page ? $served : throw new RuntimeException('Visitors do not get the page.');
}

it('shows the picture with its words in the visitor’s language, and gives nothing away', function (): void {
    $picture = keepForVisitors($this->site);
    $picture->translations()->create(['language_id' => $this->language->id, 'title' => 'Harbour', 'meta' => ['alt' => 'The harbour at dusk']]);
    $picture->translations()->create(['language_id' => $this->german->id, 'title' => 'Hafen', 'meta' => ['alt' => 'Der Hafen am Abend']]);
    $image = storedVisit(pageWithPicture($picture))->image;

    expect($image?->getAltText($this->language))->toBe('The harbour at dusk')
        ->and($image?->getAltText($this->german))->toBe('Der Hafen am Abend')
        ->and(ResolveHeadImageUrlAction::run(storedVisit(Page::query()->firstOrFail()), $this->site))->toContain('/' . $picture->id . '/');

    $html = Blade::render('<x-capell::media :media="$media" />', ['media' => $image]);
    expect($html)->toContain(pathinfo($picture->file_name, PATHINFO_FILENAME))
        ->not->toContain('image_media_id')
        ->not->toContain('capell-admin')
        ->not->toContain('wire:');
});

it('shows a replaced picture on every stored page that uses it', function (): void {
    $picture = keepForVisitors($this->site);
    $pages = [pageWithPicture($picture), pageWithPicture($picture)];
    $unrelated = pageWithPicture(keepForVisitors($this->site));

    foreach ([...$pages, $unrelated] as $page) {
        expect(storedVisit($page)->image?->getCustomProperty('replaced_at'))->toBeNull();
    }

    // Held in a variable: the file goes when nothing holds it.
    $new = UploadedFile::fake()->image('new.png', 640, 480);
    ReplaceMediaFileAction::run($picture, $new->getPathname());

    foreach ($pages as $page) {
        expect(storedVisit($page)->image?->getWidth())->toBe(640)
            ->and(storedVisit($page)->image?->getUrl())->toBe($picture->getUrl());
    }

    expect(storedVisit($unrelated)->image?->getCustomProperty('replaced_at'))->toBeNull();
});

it('shows the picture before its smaller sizes are made, and those once the queue has made them', function (): void {
    config(['queue.default' => 'database', 'media-library.queue_conversions_by_default' => true]);
    Queue::fake();
    $picture = keepForVisitors($this->site);
    $page = pageWithPicture($picture);

    expect(storedVisit($page)->image?->getAvailableUrl(['small']))->toBe($picture->getUrl());

    // What the worker does when it gets to the picture.
    config(['media-library.queue_conversions_by_default' => false]);
    resolve(FileManipulator::class)->createDerivedFiles($picture->refresh());

    expect(storedVisit($page)->image?->hasConversion('small'))->toBeTrue()
        ->and(storedVisit($page)->image?->getAvailableUrl(['small']))->toContain('small');
});

it('shows a replaced logo on the stored pages of the site, and leaves them alone for a picture nobody uses', function (): void {
    $logo = keepForVisitors($this->site);
    $unused = keepForVisitors($this->site);
    $this->site->update(['meta' => ['logo_media_id' => $logo->id]]);
    $clearedBy = static fn (Media $picture): array => resolve(CacheInvalidationRegistry::class)->planForChangedModel($picture->refresh())->rules;

    expect($clearedBy($logo))->not->toBe([])->and($clearedBy($unused))->toBe([]);
});
