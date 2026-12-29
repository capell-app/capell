<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;

/**
 * Detects which provider a pasted video link belongs to and parses it with
 * that provider's rules: YouTube and Vimeo links first, then direct video file links.
 */
final class ExternalVideoUrl
{
    private const array SERVICE_HOSTS = [
        'youtube.com' => ExternalVideoProvider::YouTube,
        'youtube-nocookie.com' => ExternalVideoProvider::YouTube,
        'googlevideo.com' => ExternalVideoProvider::YouTube,
        'vimeo.com' => ExternalVideoProvider::Vimeo,
        'vimeocdn.com' => ExternalVideoProvider::Vimeo,
    ];

    public static function parse(string $url): ?ExternalVideoData
    {
        return YouTubeVideoUrl::parse($url) ?? VimeoVideoUrl::parse($url) ?? VideoFileUrl::parse($url);
    }

    /**
     * Reparse a stored source with the rules of its own provider, so a
     * tampered record cannot switch provider or point a thumbnail elsewhere.
     */
    public static function canonical(ExternalVideoData $video): ?ExternalVideoData
    {
        return match (ExternalVideoProvider::fromStored($video->provider)) {
            ExternalVideoProvider::YouTube => YouTubeVideoUrl::parse($video->url),
            ExternalVideoProvider::Vimeo => VimeoVideoUrl::parse($video->url),
            ExternalVideoProvider::File => VideoFileUrl::parse($video->url),
            null => null,
        };
    }

    /**
     * The service a visitor's browser would ask for this video, or null for one that comes from elsewhere.
     * A link straight to a file on the service's own servers counts too: the service sees the visitor either way.
     */
    public static function service(?ExternalVideoData $video): ?ExternalVideoProvider
    {
        $provider = ExternalVideoProvider::fromStored($video?->provider);

        if ($provider !== ExternalVideoProvider::File) {
            return $provider;
        }

        $host = strtolower((string) parse_url((string) $video?->url, PHP_URL_HOST));

        foreach (self::SERVICE_HOSTS as $serviceHost => $service) {
            if ($host === $serviceHost || str_ends_with($host, '.' . $serviceHost)) {
                return $service;
            }
        }

        return null;
    }
}
