<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Media;

/**
 * Finds the byte size of a video file link when the file is served from this
 * application's public directory. Remote links and files served by a route
 * stay unknown (null). Applications that serve linked videos another way can
 * bind their own subclass in the container.
 */
class ResolveLinkedVideoFileSize
{
    public function forMedia(Media $media): ?int
    {
        $video = $media->externalVideo();

        if (! $video instanceof ExternalVideoData || ExternalVideoProvider::fromStored($video->provider) !== ExternalVideoProvider::File) {
            return null;
        }

        return $this->forUrl($video->url);
    }

    public function forUrl(string $url): ?int
    {
        $path = $this->localPath($url);

        if ($path === null) {
            return null;
        }

        $publicRoot = realpath(public_path());
        $absolute = realpath(public_path(ltrim($path, '/')));

        if ($publicRoot === false || $absolute === false || ! str_starts_with($absolute, $publicRoot . DIRECTORY_SEPARATOR) || ! is_file($absolute)) {
            return null;
        }

        $size = filesize($absolute);

        return $size === false || $size === 0 ? null : $size;
    }

    private function localPath(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        $path = rawurldecode((string) ($parts['path'] ?? ''));

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        if (! isset($parts['host'])) {
            return str_starts_with($url, '/') && ! str_starts_with($url, '//') ? $path : null;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($appHost) && strcasecmp($appHost, $parts['host']) === 0 ? $path : null;
    }
}
