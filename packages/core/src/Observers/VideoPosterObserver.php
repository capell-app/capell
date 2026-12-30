<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Models\Media;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes the picture of a video from storage once no library item shows it: after another
 * picture took its place, or after the video was deleted for good.
 */
final class VideoPosterObserver
{
    public function updated(Media $media): void
    {
        if (! $media->wasChanged('custom_properties')) {
            return;
        }

        $before = VideoPosterData::fromStored(data_get($media->getOriginal('custom_properties'), 'capell.poster'));

        if ($before instanceof VideoPosterData && $before->path !== $media->videoPoster()?->path) {
            $this->removeUnlessShown($before);
        }
    }

    public function deleted(Media $media): void
    {
        $poster = $media->videoPoster();

        if ($poster instanceof VideoPosterData && $media->isForceDeleting()) {
            $this->removeUnlessShown($poster);
        }
    }

    private function removeUnlessShown(VideoPosterData $poster): void
    {
        // After the commit: a change that is taken back still needs its picture.
        DB::afterCommit(static function () use ($poster): void {
            $shown = Media::query()->withoutGlobalScopes()->where('custom_properties->capell->poster->path', $poster->path)->exists();

            if (! $shown) {
                Storage::disk($poster->disk)->delete($poster->path);
            }
        });
    }
}
