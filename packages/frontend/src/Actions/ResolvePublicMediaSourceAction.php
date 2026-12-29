<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Frontend\Data\PublicMediaSourceData;
use Capell\Frontend\Enums\PublicMediaKind;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says how a media item reaches a visitor: as a picture, a film, a sound or a
 * document, and at which address. Every public view that prints a media
 * address asks here, so a film never becomes a picture.
 */
final class ResolvePublicMediaSourceAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> */
    public static function pictureSizes(): array
    {
        return [
            MediaConversionEnum::Large->value,
            MediaConversionEnum::Medium->value,
            MediaConversionEnum::Small->value,
            MediaConversionEnum::Thumbnail->value,
        ];
    }

    public function handle(MediaContract $media, ?string $mediaType = null, mixed $preview = null): PublicMediaSourceData
    {
        $mimeType = strtolower($media->getMimeType());
        $kind = $this->kind($media, $mimeType, $mediaType);

        if ($kind === PublicMediaKind::ProviderFilm) {
            return new PublicMediaSourceData($kind, $this->embedUrl($media), poster: $this->poster($media, $preview));
        }

        return new PublicMediaSourceData(
            kind: $kind,
            url: $media->getFullUrl(),
            // Browsers that play a .mov refuse it when it is announced as QuickTime.
            mimeType: in_array($mimeType, ['', 'video/quicktime'], true) ? null : $mimeType,
            poster: $kind === PublicMediaKind::Film ? $this->poster($media, $preview) : null,
        );
    }

    private function kind(MediaContract $media, string $mimeType, ?string $mediaType): PublicMediaKind
    {
        return match (true) {
            in_array($mimeType, ['video/youtube', 'video/vimeo'], true),
            $media instanceof Media && ExternalVideoUrl::service($media->externalVideo()) instanceof ExternalVideoProvider => PublicMediaKind::ProviderFilm,
            // A drawing that starts with a comment or a blank line is stored as plain text.
            str_starts_with($mimeType, 'image/') || $this->isDrawing($media, $mimeType) => PublicMediaKind::Picture,
            str_starts_with($mimeType, 'video/'), $mediaType === 'video' => PublicMediaKind::Film,
            str_starts_with($mimeType, 'audio/') => PublicMediaKind::Sound,
            // A document may have a picture of its first page; without one there is nothing to show but the file.
            (str_starts_with($mimeType, 'application/') || str_starts_with($mimeType, 'text/'))
                && $mimeType !== 'application/octet-stream'
                && ! $this->hasPicture($media) => PublicMediaKind::Document,
            default => PublicMediaKind::Picture,
        };
    }

    private function isDrawing(MediaContract $media, string $mimeType): bool
    {
        return str_starts_with($mimeType, 'text/')
            && strtolower(pathinfo($media->getPath(), PATHINFO_EXTENSION)) === 'svg';
    }

    /** Reads the stored link again with its provider's rules, so a tampered record embeds nothing. */
    private function embedUrl(MediaContract $media): string
    {
        $stored = $media instanceof Media ? $media->externalVideo() : null;
        $video = $stored instanceof ExternalVideoData ? ExternalVideoUrl::canonical($stored) : null;

        return $video instanceof ExternalVideoData && ExternalVideoUrl::service($video) instanceof ExternalVideoProvider
            ? $video->embedUrl
            : '';
    }

    /** The picture chosen for this place, else the video's own; both are on this site's storage. */
    private function poster(MediaContract $media, mixed $preview): ?string
    {
        if ($preview instanceof MediaContract && str_starts_with(strtolower($preview->getMimeType()), 'image/')) {
            return $preview->getAvailableFullUrl(self::pictureSizes());
        }

        return $media instanceof Media ? $media->videoPoster()?->url() : null;
    }

    private function hasPicture(MediaContract $media): bool
    {
        return array_any(self::pictureSizes(), $media->hasConversion(...));
    }
}
