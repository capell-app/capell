<?php

declare(strict_types=1);

namespace Capell\Core\Data\Media;

use Illuminate\Support\Facades\Storage;

/** Where the picture of a video is kept on this site's own storage. */
final readonly class VideoPosterData
{
    public const string Directory = 'video-posters';

    public function __construct(
        public string $disk,
        public string $path,
        public int $width = 0,
        public int $height = 0,
    ) {}

    public static function fromStored(mixed $stored): ?self
    {
        $disk = data_get($stored, 'disk');
        $path = data_get($stored, 'path');

        // Only a picture this class put there: a changed record cannot point at another file.
        if (! is_string($disk)
            || ! is_string($path)
            || preg_match('~^' . self::Directory . '/[A-Za-z0-9-]+/[a-f0-9]{16,64}\.(?:jpg|png|webp)$~', $path) !== 1
            || ! is_array(config('filesystems.disks.' . $disk))) {
            return null;
        }

        return new self($disk, $path, (int) data_get($stored, 'width', 0), (int) data_get($stored, 'height', 0));
    }

    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }

    /** @return array{disk: string, path: string, width: int, height: int} */
    public function toArray(): array
    {
        return ['disk' => $this->disk, 'path' => $this->path, 'width' => $this->width, 'height' => $this->height];
    }
}
