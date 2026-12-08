<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Illuminate\Support\Str;

/**
 * A link to a video file a browser can play natively: a site-relative path
 * such as `/videos/tour.mp4` or an http(s) URL ending in a video extension.
 */
final class VideoFileUrl
{
    /** @var list<string> */
    public const array Extensions = ['mp4', 'webm', 'ogv', 'ogg', 'mov', 'm4v'];

    public static function parse(string $url): ?ExternalVideoData
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');

        if (isset($parts['scheme'])) {
            if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
                return null;
            }
        } elseif (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }

        if (str_contains($path, '..')) {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (! in_array($extension, self::Extensions, true)) {
            return null;
        }

        $slug = Str::slug(pathinfo($path, PATHINFO_FILENAME));

        return new ExternalVideoData(
            provider: ExternalVideoProvider::File->value,
            videoId: $slug === '' ? 'video' : $slug,
            url: $url,
            embedUrl: $url,
            thumbnailUrl: '',
        );
    }
}
