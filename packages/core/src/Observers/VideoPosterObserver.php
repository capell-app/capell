<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Models\Media;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes the picture of a video from storage once no library item shows it: after another
 * picture took its place, or after the video was deleted for good.
 */
final class VideoPosterObserver
{
    /** @var list<VideoPosterData>|null The pictures of a purge, asked about in one question at its end. */
    private static ?array $collected = null;

    /** Runs a purge of many videos and asks the library once for all their pictures, instead of once for each. */
    public static function askOnceFor(Closure $purge): void
    {
        self::$collected = [];

        try {
            $purge();
        } finally {
            $posters = self::$collected;
            self::$collected = null;
            self::removeUnlessShown($posters);
        }
    }

    public function updated(Media $media): void
    {
        if (! $media->wasChanged('custom_properties')) {
            return;
        }

        $before = VideoPosterData::fromStored(data_get($media->getOriginal('custom_properties'), 'capell.poster'));

        if ($before instanceof VideoPosterData && $before->path !== $media->videoPoster()?->path) {
            $this->remove($before);
        }
    }

    public function deleted(Media $media): void
    {
        $poster = $media->videoPoster();

        if ($poster instanceof VideoPosterData && $media->isForceDeleting()) {
            $this->remove($poster);
        }
    }

    /** @param  list<VideoPosterData>  $posters */
    private static function removeUnlessShown(array $posters): void
    {
        // After the commit: a change that is taken back still needs its picture.
        DB::afterCommit(static function () use ($posters): void {
            foreach (array_chunk($posters, 500) as $some) {
                $shown = Media::query()->withoutGlobalScopes()
                    ->whereIn('custom_properties->capell->poster->path', array_map(static fn (VideoPosterData $poster): string => $poster->path, $some))
                    ->get(['id', 'custom_properties'])
                    ->map(static fn (Media $media): ?string => $media->videoPoster()?->path)
                    ->all();

                foreach ($some as $poster) {
                    if (! in_array($poster->path, $shown, true)) {
                        Storage::disk($poster->disk)->delete($poster->path);
                    }
                }
            }
        });
    }

    private function remove(VideoPosterData $poster): void
    {
        if (self::$collected !== null) {
            self::$collected[] = $poster;

            return;
        }

        self::removeUnlessShown([$poster]);
    }
}
