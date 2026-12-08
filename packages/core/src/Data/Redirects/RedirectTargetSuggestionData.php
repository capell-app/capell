<?php

declare(strict_types=1);

namespace Capell\Core\Data\Redirects;

use Capell\Core\Actions\Redirects\SuggestRedirectTargetAction;

/**
 * A published page recommended as the destination for a missing address, from
 * {@see SuggestRedirectTargetAction}.
 *
 * `confidence` is 1 to 100: how sure the match is, highest for an address the page itself once
 * had. `reason` says in plain words why this page was chosen.
 */
final readonly class RedirectTargetSuggestionData
{
    public function __construct(
        public string $targetUrl,
        public int $confidence,
        public string $reason,
    ) {}
}
