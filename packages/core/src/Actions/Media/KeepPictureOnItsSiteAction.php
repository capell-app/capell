<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\PictureInMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Asked before a record is stored, whoever stores it: a number that is no picture of the record's own site in Media is
 * left out, and a record that moves to another site takes its picture along. For a site itself, or a record that
 * belongs to one, such as a page.
 */
final class KeepPictureOnItsSiteAction
{
    use AsFake;
    use AsObject;

    /** @param  list<MediaCollectionEnum>  $places  where the record can show a picture */
    public function handle(Model $record, array $places = [MediaCollectionEnum::Image]): void
    {
        if ($record->exists && ! $record->isDirty(['meta', 'site_id'])) {
            return;
        }

        $named = [];

        foreach ($places as $place) {
            $pictureId = PictureInMedia::namedBy($record, $place);

            if ($pictureId !== null) {
                $named[$place->value] = $pictureId;
            }
        }

        if ($named === []) {
            return;
        }

        $siteId = PictureInMedia::siteOf($record);
        $pictures = Media::query()->withoutGlobalScopes()->useWritePdo()->whereKey(array_values(array_unique($named)))->get()->keyBy('id');
        $before = $record->exists && $record->isDirty('site_id') ? (clone $record)->setRawAttributes($record->getRawOriginal()) : null;
        $siteBefore = $before instanceof Model ? PictureInMedia::siteOf($before) : null;
        $brought = [];

        foreach ($places as $place) {
            $pictureId = $named[$place->value] ?? null;

            if ($pictureId === null) {
                continue;
            }

            $picture = $pictures->get($pictureId);

            // A picture in the trash may come back. A number that Media does not know goes: a later upload can get it.
            if ($picture instanceof Media && PictureInMedia::belongsTo($picture, $siteId)) {
                continue;
            }

            $meta = (array) $record->getAttribute('meta');
            Arr::forget($meta, PictureInMedia::keyFor($place));
            $record->setAttribute('meta', $meta);

            if ($before instanceof Model && $siteBefore !== null && PictureInMedia::namedBy($before, $place) === $pictureId) {
                $brought = BringPictureToSiteAction::run($record, $pictureId, $siteBefore, $brought, $place);
            }
        }
    }
}
