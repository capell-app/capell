<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Data\Media\MediaUseData;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Models\Media;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Moves a file to the trash, unless something uses it. Use is looked up again here, at the moment of deleting, so a
 * screen that was opened before the file was put on a page cannot delete it.
 *
 * @method static MediaUseData|null run(Media $media)
 */
final class DeleteMediaAction
{
    use AsFake;
    use AsObject;

    /** @return MediaUseData|null null when the file was moved to the trash, otherwise why it was not */
    public function handle(Media $media): ?MediaUseData
    {
        return $media->getConnection()->transaction(function () use ($media): ?MediaUseData {
            $file = Media::query()->withoutGlobalScopes()->lockForUpdate()->whereKey($media->getKey())->first();

            if (! $file instanceof Media) {
                return null;
            }

            $use = resolve(MediaUseFinder::class)->fresh($file);

            if ($use->preventsDeletion()) {
                return $use;
            }

            $file->delete();

            return null;
        });
    }
}
