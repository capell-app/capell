<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The video a site shows where another is missing or cannot be played: the one for the language,
 * else the one for the whole site. A chosen video that is gone counts as none.
 */
final class ResolveStandardVideoAction
{
    use AsFake;
    use AsObject;

    /** Uploads and links to a file. A video on YouTube or Vimeo does not play for somebody who said no to them. */
    public static function canStandIn(Media $media): bool
    {
        if (! $media->isVideo() || $media->trashed()) {
            return false;
        }

        $link = $media->externalVideo();

        return $link instanceof ExternalVideoData
            ? ExternalVideoProvider::fromStored(ExternalVideoUrl::canonical($link)?->provider) === ExternalVideoProvider::File
            : $media->isFileBacked();
    }

    public function handle(Site $site, ?Language $language = null): ?Media
    {
        $chosen = StandardVideoData::fromSite($site);
        $ids = array_values(array_unique(array_filter([
            $language instanceof Language ? ($chosen->languages[(int) $language->getKey()] ?? null) : null,
            $chosen->mediaId,
        ])));

        if ($ids === []) {
            return null;
        }

        $videos = Media::query()
            // Only from the site's own library: nobody can name another site's file here.
            ->where('model_type', $site->getMorphClass())
            ->where('model_id', $site->getKey())
            ->whereKey($ids)
            ->with('translations.language')
            ->get()
            ->keyBy('id');

        foreach ($ids as $id) {
            $video = $videos->get($id);

            if ($video instanceof Media && self::canStandIn($video)) {
                return $video;
            }
        }

        return null;
    }
}
