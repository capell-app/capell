<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\PictureInMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A record that is copied or moved to another site takes the picture it uses from Media with it: the new site gets its
 * own copy in Media, with its words, and the record names that one. So does a copied site. Only for a record that had
 * the picture on its site before, never for a number that somebody sent.
 */
final class BringPictureToSiteAction
{
    use AsFake;
    use AsObject;

    /**
     * Sets the record's picture; whoever calls saves the record.
     *
     * @param  array<int, int>  $brought  the copies made already, by the number of the original
     * @return array<int, int> the same with this one
     */
    public function handle(Model $record, int $pictureId, int $fromSiteId, array $brought = [], MediaCollectionEnum $place = MediaCollectionEnum::Image): array
    {
        $picture = Media::query()->with('translations')->find($pictureId);
        $site = Site::query()->find(PictureInMedia::siteOf($record));

        if (! $picture instanceof Media || ! $site instanceof Site || ! PictureInMedia::belongsTo($picture, $fromSiteId)) {
            return $brought;
        }

        if (! isset($brought[$pictureId])) {
            // A picture that has lost its file has nothing to copy, and must not stop the record.
            if (! Storage::disk($picture->disk)->exists($picture->getPathRelativeToRoot())) {
                return $brought;
            }

            $own = $picture->copy($site, PictureInMedia::COLLECTION, $picture->disk);

            if (! $own instanceof Media) {
                return $brought;
            }

            foreach ($picture->translations as $words) {
                $own->translations()->save($words->replicate());
            }

            $brought[$pictureId] = (int) $own->getKey();
        }

        $record->setAttribute('meta', [...(array) $record->getAttribute('meta'), PictureInMedia::keyFor($place) => $brought[$pictureId]]);

        return $brought;
    }
}
