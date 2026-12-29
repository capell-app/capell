<?php

declare(strict_types=1);

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Frontend\Support\Error\ErrorPageRegenerationFingerprint;
use Capell\Frontend\Support\Loader\SiteLoader;

it('gives a public page the logos and the shared picture that the site takes from the library', function (): void {
    LibraryPicture::install();
    $chosen = static fn (string $path, array $values = []): int => LibraryPicture::query()->create(['path' => $path, ...$values])->id;
    $site = Site::factory()->createOne(['meta' => [
        'logo_id' => $chosen('logo.png'), 'logo_inverted_id' => $chosen('dark.png', ['visibility' => 'private']), 'image_id' => $chosen('share.jpg'),
    ]]);
    Media::factory()->model($site)->createOne(['collection_name' => MediaCollectionEnum::Logo->value, 'file_name' => 'older.png']);

    $site = SiteLoader::loadSite(Site::query()->findOrFail($site->id), $site->language);
    throw_unless($site instanceof Site, RuntimeException::class);
    $name = static function (string $relation) use ($site): ?string {
        $picture = $site->relationLoaded($relation) ? $site->getRelation($relation) : null;

        return $picture instanceof MediaContract ? $picture->getName() : null;
    };

    expect($name('logo'))->toBe('logo.png')
        ->and($name('image'))->toBe('share.jpg')
        // Visitors may not see this one.
        ->and($name('logoInverted'))->toBeNull();
});

it('makes the stored error pages again when the site takes another logo from the library', function (): void {
    LibraryPicture::install();
    $site = Site::factory()->createOne();
    $fingerprint = resolve(ErrorPageRegenerationFingerprint::class);
    $before = $fingerprint->current($site);

    $site->update(['meta' => [...($site->meta ?? []), 'logo_id' => LibraryPicture::query()->create(['path' => 'logo.png'])->id]]);

    expect($fingerprint->current($site))->not->toBe($before);
});
