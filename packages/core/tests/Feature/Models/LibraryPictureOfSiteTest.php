<?php

declare(strict_types=1);

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Tests\Support\Media\LibraryPicture;

/** @return list<?string> the picture in this place of the site, read alone and read with a list */
function sitePictureNames(Site $site, string $relation): array
{
    $alone = Site::query()->findOrFail($site->id)->getRelationValue($relation);
    $listed = Site::query()->with($relation)->findOrFail($site->id)->getRelation($relation);

    return array_map(static fn (mixed $picture): ?string => match (true) {
        $picture instanceof Media => $picture->file_name,
        $picture instanceof MediaContract => $picture->getName(),
        default => null,
    }, [$alone, $listed]);
}

dataset('site pictures', [
    'logo' => ['logo', MediaCollectionEnum::Logo],
    'logo for dark backgrounds' => ['logoInverted', MediaCollectionEnum::LogoInverted],
    'picture for shared links' => ['image', MediaCollectionEnum::Image],
]);

it('shows the picture that the site takes from the library, before an older upload', function (string $relation, MediaCollectionEnum $place): void {
    LibraryPicture::install();
    $site = Site::factory()->createOne();
    Media::factory()->model($site)->createOne(['collection_name' => $place->value, 'file_name' => 'uploaded.jpg']);

    expect(sitePictureNames($site, $relation))->toBe(['uploaded.jpg', 'uploaded.jpg']);

    $site->update(['meta' => [$place->value . '_id' => LibraryPicture::query()->create(['path' => 'chosen.jpg'])->id]]);
    expect(sitePictureNames($site, $relation))->toBe(['chosen.jpg', 'chosen.jpg']);

    // Taking the choice away brings the upload back: nothing chosen before is lost.
    $site->update(['meta' => []]);
    expect(sitePictureNames($site, $relation))->toBe(['uploaded.jpg', 'uploaded.jpg']);
})->with('site pictures');

it('never shows a site picture that visitors may not see', function (string $relation, MediaCollectionEnum $place): void {
    LibraryPicture::install();
    $private = LibraryPicture::query()->create(['path' => 'private.jpg', 'visibility' => 'private']);
    $site = Site::factory()->createOne(['meta' => [$place->value . '_id' => $private->id]]);

    expect(sitePictureNames($site, $relation))->toBe([null, null]);
})->with('site pictures');

it('keeps the logo, the dark logo and the shared picture apart', function (): void {
    LibraryPicture::install();
    $logo = LibraryPicture::query()->create(['path' => 'logo.png']);
    $site = Site::factory()->createOne(['meta' => ['logo_id' => $logo->id]]);

    expect(sitePictureNames($site, 'logo'))->toBe(['logo.png', 'logo.png'])
        ->and(sitePictureNames($site, 'logoInverted'))->toBe([null, null])
        ->and(sitePictureNames($site, 'image'))->toBe([null, null]);
});
