<?php

declare(strict_types=1);

namespace Capell\Core\Data\Redirects;

use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;

/**
 * A missing address visitors still reach, from {@see ListRedirectSuggestionsAction}, with the
 * page recommended for it when one was found.
 *
 * `lastSeenOn` is the last UTC day a visitor reached it (`Y-m-d`), or null when it cannot be told.
 */
final readonly class RedirectSuggestionData
{
    public function __construct(
        public int $siteId,
        public int $languageId,
        public string $url,
        public int $hits,
        public ?string $lastSeenOn,
        public ?RedirectTargetSuggestionData $suggestion,
    ) {}

    /** @param array{site_id: int, language_id: int, url: string, hits: int, last_seen_on: string|null, target_url: string|null, confidence: int|null, reason: string|null} $row */
    public static function fromArray(array $row): self
    {
        return new self(
            siteId: $row['site_id'],
            languageId: $row['language_id'],
            url: $row['url'],
            hits: $row['hits'],
            lastSeenOn: $row['last_seen_on'],
            suggestion: $row['target_url'] === null ? null : new RedirectTargetSuggestionData($row['target_url'], (int) $row['confidence'], (string) $row['reason']),
        );
    }

    /** A stable key for this address, unique across sites and languages. */
    public function key(): string
    {
        return $this->siteId . ':' . $this->languageId . ':' . hash('xxh128', $this->url);
    }

    /** @return array{site_id: int, language_id: int, url: string, hits: int, last_seen_on: string|null, target_url: string|null, confidence: int|null, reason: string|null} */
    public function toArray(): array
    {
        return [
            'site_id' => $this->siteId,
            'language_id' => $this->languageId,
            'url' => $this->url,
            'hits' => $this->hits,
            'last_seen_on' => $this->lastSeenOn,
            'target_url' => $this->suggestion?->targetUrl,
            'confidence' => $this->suggestion?->confidence,
            'reason' => $this->suggestion?->reason,
        ];
    }
}
