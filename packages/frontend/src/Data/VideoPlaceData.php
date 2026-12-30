<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Spatie\LaravelData\Data;

/**
 * A place on a page where a video belongs, with everything a browser needs to choose what this
 * visitor sees. Stored pages are shared by all visitors, so nothing here depends on one.
 */
final class VideoPlaceData extends Data implements PublicRenderData
{
    public function __construct(
        public readonly ?VideoPlayerData $video = null,
        /** The site's standard video, for when the other cannot be shown. */
        public readonly ?VideoPlayerData $standard = null,
        /** The place's own picture, title and link, for when there is no video at all. */
        public readonly ?string $picture = null,
        public readonly ?string $title = null,
        public readonly ?string $linkUrl = null,
        public readonly ?string $linkLabel = null,
        /** Where the words of the video can be read, when that is not below it. */
        public readonly ?string $transcriptUrl = null,
        /** Whether the video opens in a window over the page or plays where it is. */
        public readonly bool $opensWindow = true,
        /** The shared script and stylesheet of the player. */
        public readonly string $scriptUrl = '',
        public readonly string $styleUrl = '',
    ) {}

    public function hasPictureCard(): bool
    {
        return $this->picture !== null || $this->linkUrl !== null;
    }

    /** With no video, no picture and nothing to link to, the page closes up. */
    public function isEmpty(): bool
    {
        return ! $this->video instanceof VideoPlayerData
            && ! $this->standard instanceof VideoPlayerData
            && ! $this->hasPictureCard();
    }
}
