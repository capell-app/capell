<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Models\Media;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes the picture of a video from storage once no library item shows it: after another
 * picture took its place, or after the video was deleted for good.
 */
final class VideoPosterObserver
{
    private const int GROUP = 500;

    /** While a purge runs, it removes the pictures itself. */
    private static bool $isPurging = false;

    /**
     * Deletes library items for good, each after its picture, and asks once for each group which pictures are still shown.
     *
     * The picture goes first because its row is all that names it: a purge that is stopped halfway finds the rest again the
     * next time. For the same reason an item stays while storage refuses to remove its picture.
     *
     * @param  Collection<int, Media>  $media
     * @return int How many items stay.
     */
    public static function purge(Collection $media): int
    {
        $left = 0;

        foreach ($media->chunk(self::GROUP) as $group) {
            $shown = self::shown($group->map(static fn (Media $item): ?string => $item->videoPoster()?->path)->filter()->all(), $group->modelKeys());

            foreach ($group as $item) {
                // Somebody may have restored it since the list was made.
                if (! Media::query()->withoutGlobalScopes()->useWritePdo()->whereKey($item->getKey())->whereNotNull('deleted_at')->exists()) {
                    continue;
                }

                $poster = $item->videoPoster();

                if ($poster instanceof VideoPosterData && ! in_array($poster->path, $shown, true) && ! self::isRemoved($poster)) {
                    $left++;

                    continue;
                }

                self::$isPurging = true;

                try {
                    $item->forceDelete();
                } finally {
                    self::$isPurging = false;
                }
            }
        }

        return $left;
    }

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

        if ($poster instanceof VideoPosterData && $media->isForceDeleting() && ! self::$isPurging) {
            $this->removeUnlessShown($poster);
        }
    }

    /**
     * @param  array<array-key, string>  $paths
     * @param  array<array-key, mixed>  $except  Keys of items that are about to go.
     * @return list<string> The pictures among these that another library item shows.
     */
    private static function shown(array $paths, array $except): array
    {
        if ($paths === []) {
            return [];
        }

        return array_values(Media::query()->withoutGlobalScopes()
            ->whereIn('custom_properties->capell->poster->path', array_values(array_unique($paths)))
            ->whereKeyNot($except)
            ->get(['id', 'custom_properties'])
            ->map(static fn (Media $media): ?string => $media->videoPoster()?->path)
            ->filter()
            ->all());
    }

    private static function isRemoved(VideoPosterData $poster): bool
    {
        try {
            return Storage::disk($poster->disk)->delete($poster->path);
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }
    }

    private function removeUnlessShown(VideoPosterData $poster): void
    {
        // After the commit: a change that is taken back still needs its picture.
        DB::afterCommit(static function () use ($poster): void {
            if (self::shown([$poster->path], []) === []) {
                Storage::disk($poster->disk)->delete($poster->path);
            }
        });
    }
}
