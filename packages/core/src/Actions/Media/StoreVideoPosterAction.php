<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Models\Media;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Keeps the picture of a video on this site's own public storage. The address holds nothing
 * about the library item but a random name. The caller saves the video.
 */
final class StoreVideoPosterAction
{
    use AsFake;
    use AsObject;

    public const int MaximumBytes = 5 * 1024 * 1024;

    private const int MAXIMUM_SIDE = 8000;

    private const array EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /**
     * @throws RuntimeException when the bytes are not a picture every browser shows
     */
    public function handle(Media $media, string $picture): void
    {
        $size = $picture !== '' && strlen($picture) <= self::MaximumBytes ? @getimagesizefromstring($picture) : false;
        $extension = $size === false ? null : (self::EXTENSIONS[$size[2]] ?? null);

        throw_if(
            $size === false || $extension === null || max($size[0], $size[1]) > self::MAXIMUM_SIDE || min($size[0], $size[1]) < 1,
            RuntimeException::class,
            (string) __('capell::message.video_picture_refused'),
        );

        $disk = $this->publicDisk();
        $path = implode('/', [VideoPosterData::Directory, Str::uuid()->toString(), substr(hash('sha256', $picture), 0, 32) . '.' . $extension]);

        throw_unless(Storage::disk($disk)->put($path, $picture, 'public'), RuntimeException::class, 'The picture of the video could not be stored.');

        $media->setVideoPoster(new VideoPosterData($disk, $path, $size[0], $size[1]));
    }

    /** The disk uploads go to, or the public one where uploads are private. */
    private function publicDisk(): string
    {
        $disk = config('media-library.disk_name', 'public');

        return is_string($disk) && config('filesystems.disks.' . $disk . '.visibility') === 'public' ? $disk : 'public';
    }
}
