<?php

declare(strict_types=1);

namespace Capell\Core\Data\Media;

use Capell\Core\Models\Site;

/** Which videos a site has chosen to show where another cannot be played. */
final readonly class StandardVideoData
{
    public const string META_KEY = 'standard_video';

    /** @param array<int, int> $languages the video for each language that has its own, by language */
    public function __construct(
        public ?int $mediaId = null,
        public array $languages = [],
    ) {}

    public static function fromSite(Site $site): self
    {
        return self::fromMeta($site->meta);
    }

    /** @param array<array-key, mixed>|null $meta */
    public static function fromMeta(?array $meta): self
    {
        $stored = $meta[self::META_KEY] ?? null;
        $languages = [];

        foreach ((array) data_get($stored, 'languages', []) as $row) {
            $languageId = data_get($row, 'language_id');
            $mediaId = data_get($row, 'media_id');

            if (is_numeric($languageId) && is_numeric($mediaId) && (int) $mediaId > 0) {
                $languages[(int) $languageId] = (int) $mediaId;
            }
        }

        $mediaId = data_get($stored, 'media_id');

        return new self(is_numeric($mediaId) && (int) $mediaId > 0 ? (int) $mediaId : null, $languages);
    }

    /** @return list<int> */
    public function mediaIds(): array
    {
        return array_values(array_unique(array_filter([$this->mediaId, ...array_values($this->languages)])));
    }
}
