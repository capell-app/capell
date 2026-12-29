<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Spatie\LaravelData\Data;

/** One video as a visitor's browser needs it: where it plays from, its picture and its words. */
final class VideoPlayerData extends Data implements PublicRenderData
{
    /** @param list<VideoTrackData> $tracks */
    public function __construct(
        /** The player that shows it: `file`, `youtube` or `vimeo`. */
        public readonly string $provider,
        /** The file, or the address of the service's player. */
        public readonly string $url,
        /** What opens without our player: the file, or the video's page on the service. */
        public readonly string $watchUrl,
        public readonly string $title,
        /** What people call the service the video plays from; empty for a file. */
        public readonly string $serviceName = '',
        public readonly ?string $mimeType = null,
        /** A picture on this site's own storage. */
        public readonly ?string $poster = null,
        public readonly array $tracks = [],
        public readonly ?string $transcript = null,
        /** The language of the transcript when it is not the page's own. */
        public readonly ?string $transcriptLanguage = null,
        /** `youtube` or `vimeo` when a visitor is asked before it loads. */
        public readonly ?string $consentPurpose = null,
    ) {}

    public function playsFromService(): bool
    {
        return $this->serviceName !== '';
    }
}
