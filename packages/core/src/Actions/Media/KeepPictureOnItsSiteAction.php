<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Media\PictureInMedia;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Asked before a page is stored, whoever stores it: a number that is no picture of the page's own site in Media is left
 * out, and a page that moves to another site takes its picture along.
 */
final class KeepPictureOnItsSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page): void
    {
        $pictureId = PictureInMedia::namedBy($page);

        if ($pictureId === null || ($page->exists && ! $page->isDirty(['meta', 'site_id']))) {
            return;
        }

        $siteId = PictureInMedia::siteOf($page);
        $picture = Media::query()->withoutGlobalScopes()->useWritePdo()->find($pictureId);

        // A picture in the trash may come back. A number that Media does not know goes: a later upload can get it.
        if ($picture instanceof Media && PictureInMedia::belongsTo($picture, $siteId)) {
            return;
        }

        $meta = $page->meta ?? [];
        Arr::forget($meta, PictureInMedia::keyFor(MediaCollectionEnum::Image));
        $page->meta = $meta;

        $before = $page->exists && $page->isDirty('site_id') ? (clone $page)->setRawAttributes($page->getRawOriginal()) : null;

        if ($before instanceof Page && PictureInMedia::namedBy($before) === $pictureId && $before->site_id !== null) {
            BringPictureToSiteAction::run($page, $pictureId, (int) $before->site_id);
        }
    }
}
