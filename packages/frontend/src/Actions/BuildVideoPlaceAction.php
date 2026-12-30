<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\Media\ResolveStandardVideoAction;
use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\VideoPlaceData;
use Capell\Frontend\Data\VideoPlayerData;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\Media\VideoPlayerAssets;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Prepares a place for a video, for `<x-capell::media.film>`. Call it before the view is rendered.
 *
 * The video that was chosen comes first, then the site's standard video, then the place's own
 * picture and link. A video that was deleted is not shown again, and neither are its title and picture.
 */
final class BuildVideoPlaceAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly VideoPlayerAssets $assets) {}

    /**
     * @param  ?Media  $video  the chosen video; null when there is none or it was deleted
     * @param  ?Language  $language  the page's language, which is used without one
     * @param  ?string  $title  the place's own title; the video's own title is used without one
     * @param  ?MediaContract  $picture  the place's own picture, shown before the video plays
     * @param  ?string  $linkUrl  where the place leads without a video, such as the list of videos
     * @param  ?string  $transcriptUrl  the page the transcript is on; without it, the transcript is folded below the video
     */
    public function handle(
        ?Media $video,
        ?Site $site = null,
        ?Language $language = null,
        ?string $title = null,
        ?MediaContract $picture = null,
        ?string $linkUrl = null,
        ?string $linkLabel = null,
        ?string $transcriptUrl = null,
        bool $opensWindow = true,
    ): VideoPlaceData {
        $language ??= Frontend::language();
        $player = $video instanceof Media ? BuildVideoPlayerAction::run($video, $language, $title, $picture) : null;
        $standardVideo = $site instanceof Site ? ResolveStandardVideoAction::run($site, $language) : null;

        // It cannot stand in for itself.
        if ($standardVideo instanceof Media && $player instanceof VideoPlayerData && $standardVideo->is($video)) {
            $standardVideo = null;
        }

        return new VideoPlaceData(
            video: $player,
            standard: $standardVideo instanceof Media ? BuildVideoPlayerAction::run($standardVideo, $language) : null,
            picture: $picture instanceof MediaContract && str_starts_with(strtolower($picture->getMimeType()), 'image/')
                ? $picture->getAvailableFullUrl(ResolvePublicMediaSourceAction::pictureSizes())
                : null,
            title: $title,
            linkUrl: $linkUrl,
            linkLabel: $linkLabel,
            transcriptUrl: $transcriptUrl,
            opensWindow: $opensWindow,
            scriptUrl: $this->assets->url(VideoPlayerAssets::Script),
            styleUrl: $this->assets->url(VideoPlayerAssets::Style),
        );
    }
}
