<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Media;

/** Readable file type and file name for a media item, including linked videos. */
final class MediaDisplay
{
    public static function typeLabel(Media $media): string
    {
        return match ($media->externalVideoProvider()) {
            ExternalVideoProvider::YouTube => (string) __('capell-admin::media.external_video_provider_labels.youtube'),
            ExternalVideoProvider::Vimeo => (string) __('capell-admin::media.external_video_provider_labels.vimeo'),
            ExternalVideoProvider::File => (string) __('capell-admin::media.external_video_provider_labels.file'),
            null => (string) $media->mime_type,
        };
    }

    /** How long a video plays, as people write it: 1:12, or 1:02:03 for more than an hour. */
    public static function length(Media $media): ?string
    {
        $seconds = $media->videoLength();

        if ($seconds === null) {
            return null;
        }

        return $seconds < 3600
            ? sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60)
            : sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /** Why a pasted link cannot replace the source of a video from this provider. */
    public static function providerMismatchMessage(ExternalVideoProvider $provider): string
    {
        return match ($provider) {
            ExternalVideoProvider::YouTube => (string) __('capell-admin::media.external_video_validation.youtube'),
            ExternalVideoProvider::Vimeo => (string) __('capell-admin::media.external_video_validation.vimeo'),
            ExternalVideoProvider::File => (string) __('capell-admin::media.external_video_validation.file'),
        };
    }

    /** The name people gave the file. Its stored file name is a random code, so that shows only when there is no name. */
    public static function name(Media $media): string
    {
        $name = mb_trim((string) $media->name);

        return $name !== '' ? $name : self::fileName($media);
    }

    /**
     * The address of its picture on a screen of Media. A replaced file keeps its address, so a browser would go on showing
     * the one it has. An address with a signature is new each time, and may not be added to.
     */
    public static function pictureUrl(Media $media, string $url): string
    {
        $replaced = $media->getCustomProperty('replaced_at');

        return ! is_string($replaced) || $url === '' || str_contains($url, '?') ? $url : $url . '?v=' . rawurlencode($replaced);
    }

    /** YouTube and Vimeo items store a bookkeeping file name; show the video id instead. */
    public static function fileName(Media $media): string
    {
        if ($media->externalVideoProvider()?->isStreamingService() === true) {
            return (string) $media->externalVideo()?->videoId;
        }

        return (string) $media->file_name;
    }
}
