<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Spatie\LaravelData\Data;

/** The captions of a video in one language. */
final class VideoTrackData extends Data implements PublicRenderData
{
    public function __construct(
        public readonly string $language,
        public readonly string $label,
        public readonly string $url,
        /** Whether the player shows these captions from the start. */
        public readonly bool $default = false,
    ) {}
}
