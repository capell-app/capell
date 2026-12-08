<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Models\RedirectSuggestionDismissal;

/**
 * Records that an editor chose not to redirect a missing address, so the suggested redirects
 * list stops offering it. Dismissing the same address again changes nothing.
 */
final readonly class DismissRedirectSuggestionAction
{
    public function execute(int $siteId, int $languageId, string $url, ?int $userId): RedirectSuggestionDismissal
    {
        $dismissal = RedirectSuggestionDismissal::query()->firstOrCreate(
            ['site_id' => $siteId, 'language_id' => $languageId, 'url' => $url],
            ['dismissed_by' => $userId],
        );

        ListRedirectSuggestionsAction::forget();

        return $dismissal;
    }
}
