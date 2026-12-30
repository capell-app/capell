<?php

declare(strict_types=1);

namespace Capell\Core\Data\Media;

use Capell\Core\Support\Media\VideoChapters;

/** What a video shows and says, in one language. */
final readonly class VideoWordsData
{
    public function __construct(
        public ?string $title,
        /** Two or three sentences on what the video shows. */
        public ?string $description,
        /** Everything that is said, as plain text. */
        public ?string $transcript,
        /** One chapter on each line, "0:38 How wet the dough should be"; see {@see VideoChapters}. */
        public ?string $chapters,
        public ?VideoCaptionsData $captions,
    ) {}

    /** @param array<array-key, mixed>|null $meta */
    public static function fromTranslation(?string $title, ?array $meta): self
    {
        return new self(
            title: self::words($title),
            description: self::words($meta['description'] ?? null),
            transcript: self::words($meta['transcript'] ?? null),
            chapters: self::words($meta['chapters'] ?? null),
            captions: VideoCaptionsData::fromStored($meta['captions'] ?? null),
        );
    }

    private static function words(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
