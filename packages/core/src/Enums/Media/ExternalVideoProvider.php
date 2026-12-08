<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Media;

/**
 * Where a linked (not uploaded) video plays from.
 *
 * Records written before file links were recognised carry the provider
 * `local`; they are direct video files too, so they read as File. Their
 * stored value is left alone because public themes branch on it.
 */
enum ExternalVideoProvider: string
{
    case YouTube = 'youtube';

    case File = 'file';

    public const string LegacyFileValue = 'local';

    public static function fromStored(?string $value): ?self
    {
        if ($value === self::LegacyFileValue) {
            return self::File;
        }

        return $value === null ? null : self::tryFrom($value);
    }

    /** The bookkeeping MIME type stored on the media row for this provider. */
    public function mimeType(string $url): string
    {
        if ($this === self::YouTube) {
            return 'video/youtube';
        }

        return match (strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'webm' => 'video/webm',
            'ogv', 'ogg' => 'video/ogg',
            'mov' => 'video/quicktime',
            'm4v' => 'video/x-m4v',
            default => 'video/mp4',
        };
    }
}
