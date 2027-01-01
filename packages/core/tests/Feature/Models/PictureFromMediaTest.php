<?php

declare(strict_types=1);

use Capell\Core\Actions\SiteReplicatedAction;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->createOne();
    $this->picture = pictureKeptIn($this->site, 'harbour.jpg');
});

function pictureKeptIn(Site $site, string $file, string $collection = 'uploads'): Media
{
    $added = $site->addMedia(UploadedFile::fake()->image($file, 900, 600))->toMediaCollection($collection, 'public');

    return Media::query()->whereKey($added->getKey())->firstOrFail();
}

function pageUsing(Media $picture, ?Site $site = null): Page
{
    return Page::factory()->createOne([
        'site_id' => ($site ?? test()->site)->id,
        'meta' => ['image_source' => ['type' => 'media'], 'image_media_id' => $picture->id],
    ]);
}

/** Written past every check, as an import or somebody with the database would. */
function storePictureNumber(Page $page, int $number): Page
{
    DB::table($page->getTable())->where('id', $page->id)->update(['meta' => json_encode(['image_media_id' => $number])]);

    return $page;
}

/** @return list<int|null> the picture of a page read alone, and read with a list */
function pictureShownOn(Page $page): array
{
    return [
        Page::query()->findOrFail($page->id)->image?->id,
        Page::query()->with('image')->findOrFail($page->id)->getRelation('image')?->id,
    ];
}

it('shows a picture of Media on every page that names it, in every size, without a copy', function (): void {
    $pages = [pageUsing($this->picture), pageUsing($this->picture)];
    $files = Media::query()->count();

    foreach ($pages as $page) {
        expect(pictureShownOn($page))->toBe([$this->picture->id, $this->picture->id]);
    }

    $shown = Page::query()->findOrFail($pages[0]->id)->image;

    foreach (MediaConversionEnum::cases() as $size) {
        expect($shown?->hasConversion($size->value))->toBeTrue()
            ->and(Storage::disk('public')->exists((string) $shown?->getPathRelativeToRoot($size->value)))->toBeTrue();
    }

    expect(Media::query()->count())->toBe($files);
});

it('reads the pictures of a list and their words together, not page by page', function (): void {
    $read = static function (Page ...$pages): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = Page::query()->with('image')->findMany(array_map(static fn (Page $page): int => $page->id, $pages));
        $words = $listed->map(static fn (Page $page): int => (int) $page->getRelation('image')?->translations->count());
        DB::disableQueryLog();
        expect($words)->toHaveCount(count($pages));

        return count(DB::getQueryLog());
    };
    $one = pageUsing($this->picture);

    expect($read($one, pageUsing(pictureKeptIn($this->site, 'market.jpg')), pageUsing(pictureKeptIn($this->site, 'bridge.jpg'))))->toBe($read($one));
});

it('shows the picture of Media before an older upload, and the upload again once it is taken out', function (): void {
    $page = pageUsing($this->picture);
    $upload = Media::factory()->model($page)->createOne(['collection_name' => 'image']);
    expect(pictureShownOn($page))->toBe([$this->picture->id, $this->picture->id]);

    $page->refresh()->update(['meta' => ['image_source' => ['type' => 'media']]]);

    expect(pictureShownOn($page))->toBe([$upload->id, $upload->id]);
});

it('never takes a number of one library for a number of the other', function (): void {
    LibraryPicture::install();

    while ((int) LibraryPicture::query()->max('id') < $this->picture->id) {
        LibraryPicture::query()->create(['path' => 'of-the-package.jpg']);
    }

    $fromPackage = Page::factory()->createOne(['site_id' => $this->site->id, 'meta' => ['image_id' => $this->picture->id]]);

    expect(Page::query()->findOrFail($fromPackage->id)->image)->toBeInstanceOf(LibraryPicture::class)
        // The package's number is no use of the file in Media that has the same one.
        ->and(MediaLinkedInText::keysAmong([$this->picture]))->toBe([])
        ->and(Page::query()->findOrFail(pageUsing($this->picture)->id)->image)->toBeInstanceOf(Media::class);

    config()->set('capell.media.model', Media::class);

    expect(pictureShownOn($fromPackage))->toBe([null, null]);
});

it('neither stores nor shows a picture that the site may not use', function (Closure $picture): void {
    $forged = $picture($this->site);
    $page = pageUsing($forged);

    expect(PictureInMedia::namedBy($page->refresh()))->toBeNull()
        ->and(pictureShownOn(storePictureNumber($page, $forged->id)))->toBe([null, null]);
})->with([
    'of another site' => [static fn (Site $site): Media => pictureKeptIn(Site::factory()->createOne(), 'theirs.jpg')],
    'uploaded for another page' => [static fn (Site $site): Media => Media::factory()->model(Page::factory()->createOne(['site_id' => $site->id]))->createOne(['collection_name' => 'image'])],
    'the logo of the site' => [static fn (Site $site): Media => pictureKeptIn($site, 'logo.png', 'logo')],
]);

it('never shows or offers a private file, or one that is no picture', function (array $values): void {
    config()->set('filesystems.disks.closed', ['driver' => 'local', 'root' => storage_path('app/closed')]);
    $page = pageUsing($this->picture);
    $offered = static fn (): array => PictureInMedia::offeredTo(Media::query(), test()->site->id)->pluck('id')->all();
    expect($offered())->toBe([$this->picture->id]);

    DB::table($this->picture->getTable())->where('id', $this->picture->id)->update($values);

    expect(pictureShownOn($page))->toBe([null, null])->and($offered())->toBe([]);
})->with([
    'private' => [['disk' => 'closed']],
    'private in its smaller sizes' => [['conversions_disk' => 'closed']],
    'a document' => [['mime_type' => 'application/pdf']],
]);

it('counts a picture as in use on a page and in what somebody is still writing', function (): void {
    $named = static fn (): array => MediaLinkedInText::keysAmong([test()->picture]);
    expect($named())->toBe([])->and(MediaUse::isUsed($this->picture))->toBeFalse();

    $page = pageUsing($this->picture);
    defer()->invoke();
    expect(MediaUse::isUsed($this->picture))->toBeTrue()->and($named())->toBe([$this->picture->id]);

    $page->refresh()->update(['meta' => []]);
    defer()->invoke();
    expect(MediaUse::isUsed($this->picture))->toBeFalse()->and($named())->toBe([]);

    PageDraft::query()->forceCreate([
        'site_id' => $this->site->id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'revision' => (string) Str::uuid(), 'saved_at' => now(),
        'parts' => ['form' => ['meta' => ['image_media_id' => (string) $this->picture->id]]],
    ]);

    expect($named())->toBe([$this->picture->id]);
});

it('keeps a picture in the trash that a page still names', function (): void {
    pageUsing($this->picture);
    Media::query()->whereKey($this->picture->id)->update(['deleted_at' => now()->subYear()]);

    Artisan::call('capell:purge-soft-deleted-media');

    expect(Media::withTrashed()->find($this->picture->id))->not->toBeNull();
});

it('takes the picture along, once, when a site is copied', function (): void {
    $language = Language::factory()->createOne();
    $this->picture->translations()->create(['language_id' => $language->id, 'title' => 'The harbour']);
    pageUsing($this->picture);
    pageUsing($this->picture);

    $copy = SiteReplicatedAction::run($this->site, ['copy_pages' => true]);
    $shown = $copy->pages()->with('image')->get()->map(static fn (Page $page): Media => $page->image ?? throw new RuntimeException('A copied page has lost its picture.'));

    expect($shown)->toHaveCount(2)
        ->and($shown->pluck('id')->unique())->toHaveCount(1)
        ->and(PictureInMedia::belongsTo($shown->firstOrFail(), $copy->id))->toBeTrue()
        ->and($shown->firstOrFail()->translations->pluck('title')->all())->toBe(['The harbour'])
        ->and(Storage::disk('public')->exists($shown->firstOrFail()->getPathRelativeToRoot()))->toBeTrue();
});

it('takes the picture along when a page moves to another site', function (): void {
    $page = pageUsing($this->picture);
    $other = Site::factory()->createOne();

    $page->refresh()->update(['site_id' => $other->id]);

    $shown = Page::query()->findOrFail($page->id)->image;
    expect($shown instanceof Media && PictureInMedia::belongsTo($shown, $other->id))->toBeTrue()
        ->and(Media::query()->find($this->picture->id))->not->toBeNull();
});

it('does not fetch another site’s picture for a page that only names it while it moves', function (): void {
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    $theirs = pictureKeptIn(Site::factory()->createOne(), 'theirs.jpg');
    $files = Media::query()->count();

    $page->update(['site_id' => Site::factory()->createOne()->id, 'meta' => ['image_media_id' => $theirs->id]]);

    expect(PictureInMedia::namedBy($page->refresh()))->toBeNull()->and(Media::query()->count())->toBe($files);
});

it('does not show a later upload on a page that was stored with a number Media did not know', function (): void {
    $unknown = (int) Media::query()->withoutGlobalScopes()->max('id') + 1;
    $page = Page::factory()->createOne([
        'site_id' => $this->site->id,
        'meta' => ['image_source' => ['type' => 'media'], 'image_media_id' => $unknown],
    ]);

    DB::table($this->picture->getTable())->where('id', $this->picture->id)->update(['id' => $unknown]);

    expect(pictureShownOn($page))->toBe([null, null]);
});
