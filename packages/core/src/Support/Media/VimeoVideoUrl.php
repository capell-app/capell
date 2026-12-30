<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;

/**
 * A Vimeo link as people copy it: the video's page, its page in a channel, group or
 * showcase, or the player's address. An unlisted video keeps the code that opens it.
 */
final class VimeoVideoUrl
{
    public static function parse(string $url): ?ExternalVideoData
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = trim($parts['path'] ?? '', '/');
        parse_str($parts['query'] ?? '', $query);

        $pattern = match ($host) {
            'player.vimeo.com' => '~^video/(?<id>\d{1,20})$~',
            'vimeo.com', 'www.vimeo.com' => '~^(?:channels/[\w-]+/|groups/[\w-]+/videos/|(?:album|showcase)/\d+/video/|video/)?(?<id>\d{1,20})(?:/(?<code>[A-Za-z0-9]{6,40}))?$~',
            default => null,
        };

        if ($pattern === null || preg_match($pattern, $path, $match) !== 1) {
            return null;
        }

        $code = $match['code'] ?? $query['h'] ?? '';
        $code = is_string($code) && preg_match('/^[A-Za-z0-9]{6,40}$/', $code) === 1 ? $code : '';

        return new ExternalVideoData(
            provider: ExternalVideoProvider::Vimeo->value,
            videoId: $match['id'],
            url: $url,
            embedUrl: sprintf('https://player.vimeo.com/video/%s?%sdnt=1', $match['id'], $code === '' ? '' : 'h=' . $code . '&'),
            // Vimeo names a picture only when it is asked; see FetchProvidedVideoDetailsAction.
            thumbnailUrl: '',
        );
    }

    /** The video's own page on Vimeo, with the code of an unlisted one. */
    public static function watchUrl(ExternalVideoData $video): string
    {
        parse_str((string) parse_url($video->embedUrl, PHP_URL_QUERY), $query);
        $code = $query['h'] ?? null;

        return 'https://vimeo.com/' . $video->videoId . (is_string($code) ? '/' . $code : '');
    }
}
