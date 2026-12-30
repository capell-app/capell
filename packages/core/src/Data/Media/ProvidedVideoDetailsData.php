<?php

declare(strict_types=1);

namespace Capell\Core\Data\Media;

/** What YouTube or Vimeo says about a video when its link is added. */
final readonly class ProvidedVideoDetailsData
{
    public function __construct(
        public ?string $title = null,
        /** The bytes of its picture, not checked yet. */
        public ?string $picture = null,
        /** Whole seconds; only Vimeo says it. */
        public ?int $length = null,
    ) {}
}
