<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Contracts\Media\MediaContract;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

/** Whether an anonymous visitor may be shown a file. */
final class VisitorMedia
{
    /**
     * An allow-list: only an Eloquent media row on a disk configured as public (and a public conversions disk, when it
     * has one) may be shown. A Spatie row has no visibility of its own, so its disk decides. Every other backend must
     * record public visibility on the row.
     */
    public static function mayBeShown(MediaContract $media): bool
    {
        if (! $media instanceof Model) {
            return false;
        }

        $attributes = $media->getAttributes();

        if (! $media instanceof SpatieMedia && ($attributes['visibility'] ?? null) !== 'public') {
            return false;
        }

        $disk = $attributes['disk'] ?? null;

        if (! is_string($disk) || ! self::isPublicDisk($disk)) {
            return false;
        }

        $conversionsDisk = $attributes['conversions_disk'] ?? null;

        return $conversionsDisk === null || $conversionsDisk === '' || (is_string($conversionsDisk) && self::isPublicDisk($conversionsDisk));
    }

    /** @return list<string> */
    public static function publicDisks(): array
    {
        $disks = config('filesystems.disks');

        return array_values(array_filter(
            array_map(strval(...), array_keys(is_array($disks) ? $disks : [])),
            self::isPublicDisk(...),
        ));
    }

    private static function isPublicDisk(string $disk): bool
    {
        $config = config('filesystems.disks.' . $disk);

        return is_array($config) && ($config['visibility'] ?? null) === 'public';
    }
}
