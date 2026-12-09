<?php

declare(strict_types=1);

namespace Capell\Core\Data\Redirects;

use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;

/** A missing address visitors still reach, with the suggested target if one was found. */
final readonly class RedirectSuggestionData
{
    public function __construct(
        public int $siteId,
        public int $languageId,
        public string $url,
        public int $hits,
        public ?string $targetUrl,
    ) {}

    /** A key unique across sites and languages, for {@see ListRedirectSuggestionsAction} rows. */
    public function key(): string
    {
        return $this->siteId . ':' . $this->languageId . ':' . hash('xxh128', $this->url);
    }
}
