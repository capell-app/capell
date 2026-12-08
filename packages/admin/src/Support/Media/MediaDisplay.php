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
        $provider = $media->externalVideoProvider();

        return $provider instanceof ExternalVideoProvider
            ? (string) __('capell-admin::media.external_video_provider_labels.' . $provider->value)
            : (string) $media->mime_type;
    }

    /** YouTube items store a bookkeeping file name; show the video id instead. */
    public static function fileName(Media $media): string
    {
        if ($media->externalVideoProvider() === ExternalVideoProvider::YouTube) {
            return (string) $media->externalVideo()?->videoId;
        }

        return (string) $media->file_name;
    }
}
