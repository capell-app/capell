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
}
