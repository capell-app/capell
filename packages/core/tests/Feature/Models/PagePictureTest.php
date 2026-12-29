<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Illuminate\Support\Facades\DB;

function pagePictureLibraryItem(string $path, array $values = []): LibraryPicture
{
    return LibraryPicture::query()->create(['path' => $path, ...$values])->refresh();
}

function pageNamingPicture(int $picture, array $source = ['type' => 'media']): Page
{
    return Page::factory()->createOne(['meta' => ['image_source' => $source, 'image_id' => $picture]]);
}

/** The picture as a page shows it, read alone and read with a list. */
function shownPicturePaths(Page $page): array
{
    $alone = Page::query()->findOrFail($page->id)->image;
    $listed = Page::query()->with('image')->findOrFail($page->id)->getRelation('image');

    return array_map(static fn (mixed $picture): ?string => match (true) {
        $picture instanceof LibraryPicture => $picture->getPath(),
        $picture instanceof Media => $picture->file_name,
        default => null,
    }, [$alone, $listed]);
}

function uploadPictureTo(Page $page, string $file): void
{
    Media::factory()->model($page)->createOne(['collection_name' => 'image', 'file_name' => $file]);
}

it('shows a page picture chosen from the library', function (): void {
    LibraryPicture::install();

    expect(shownPicturePaths(pageNamingPicture(pagePictureLibraryItem('chosen.jpg')->id)))->toBe(['chosen.jpg', 'chosen.jpg']);
});

it('gives every page of a list its own picture without a query for each page', function (): void {
    LibraryPicture::install();
    $first = pageNamingPicture(pagePictureLibraryItem('first.jpg')->id);
    $second = pageNamingPicture(pagePictureLibraryItem('second.jpg')->id);
    $uploaded = Page::factory()->createOne();
    uploadPictureTo($uploaded, 'uploaded.jpg');
    $without = Page::factory()->createOne();

    $libraryQueries = 0;
    DB::listen(static function ($query) use (&$libraryQueries): void {
        $libraryQueries += str_contains((string) $query->sql, 'fixture_library_pictures') ? 1 : 0;
    });
    $pages = Page::query()->with('image')->findMany([$first->id, $second->id, $uploaded->id, $without->id]);
    $listed = static fn (Page $page): Page => $pages->firstOrFail('id', $page->id);

    expect($listed($first)->image?->getName())->toBe('first.jpg')
        ->and($listed($second)->image?->getName())->toBe('second.jpg')
        ->and($listed($uploaded)->image?->file_name)->toBe('uploaded.jpg')
        ->and($listed($without)->image)->toBeNull()
        ->and($libraryQueries)->toBe(1);
});

it('shows the picture chosen from the library before an older upload', function (): void {
    LibraryPicture::install();
    $page = pageNamingPicture(pagePictureLibraryItem('chosen.jpg')->id);
    uploadPictureTo($page, 'older.jpg');

    expect(shownPicturePaths($page))->toBe(['chosen.jpg', 'chosen.jpg']);
});

it('never shows a library file that a visitor may not see or that is no picture', function (array $values): void {
    LibraryPicture::install();
    config()->set('filesystems.disks.closed', ['driver' => 'local', 'root' => storage_path('app/closed')]);

    expect(shownPicturePaths(pageNamingPicture(pagePictureLibraryItem('hidden.jpg', $values)->id)))->toBe([null, null]);
})->with([
    'private file' => [['visibility' => 'private']],
    'file on a disk that is not public' => [['disk' => 'closed']],
    'document' => [['type' => 'application/pdf']],
]);

it('leaves no picture behind when it is removed from the library', function (): void {
    LibraryPicture::install();
    $picture = pagePictureLibraryItem('chosen.jpg');
    $page = pageNamingPicture($picture->id);
    $picture->delete();

    expect(shownPicturePaths($page))->toBe([null, null]);

    $picture->forceDelete();

    expect(shownPicturePaths($page))->toBe([null, null]);
});

it('does not show the library picture once a link or a file took its place', function (string $type): void {
    LibraryPicture::install();

    expect(shownPicturePaths(pageNamingPicture(pagePictureLibraryItem('before.jpg')->id, ['type' => $type])))->toBe([null, null]);
})->with(['url', 'upload']);

it('keeps the uploaded picture of a page where no other library is installed', function (): void {
    $page = Page::factory()->createOne();
    $other = Media::factory()->model($page->site)->createOne(['file_name' => 'of-the-site.jpg']);
    $page->update(['meta' => ['image_id' => $other->id]]);
    uploadPictureTo($page, 'uploaded.jpg');

    expect(shownPicturePaths($page))->toBe(['uploaded.jpg', 'uploaded.jpg']);
});

it('can be read by a theme that loads the texts of every picture', function (): void {
    LibraryPicture::install();
    $chosen = pageNamingPicture(pagePictureLibraryItem('chosen.jpg')->id);
    $uploaded = Page::factory()->createOne();
    uploadPictureTo($uploaded, 'uploaded.jpg');

    $pages = Page::query()->findMany([$chosen->id, $uploaded->id])->loadMissing('image.translations.language');
    $listed = static fn (Page $page): Page => $pages->firstOrFail('id', $page->id);

    expect($listed($chosen)->image?->getName())->toBe('chosen.jpg')
        ->and($listed($uploaded)->image?->file_name)->toBe('uploaded.jpg')
        ->and(Page::query()->findOrFail($chosen->id)->loadMissing('image.translations.language')->image?->getName())->toBe('chosen.jpg');
});
