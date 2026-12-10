<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\GlobalSearch;

use Capell\Admin\Actions\Search\BuildActionSearchEntriesAction;
use Capell\Admin\Actions\Search\BuildSettingsSearchEntriesAction;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Override;

/**
 * The admin search box: Filament's record results (pages, media and the rest), followed by
 * the settings and the actions the person can open. Each group is kept short.
 */
final class CapellGlobalSearchProvider extends DefaultGlobalSearchProvider
{
    public const int GROUP_LIMIT = 5;

    #[Override]
    public function getResults(string $query): GlobalSearchResults
    {
        $results = parent::getResults($query) ?? GlobalSearchResults::make();

        if (trim($query) === '') {
            return $results;
        }

        $seen = [];
        foreach ([
            (string) __('capell-admin::palette.search_settings') => BuildSettingsSearchEntriesAction::run(),
            (string) __('capell-admin::palette.search_actions') => BuildActionSearchEntriesAction::run(),
        ] as $group => $entries) {
            $matches = $this->matches($entries, $query, $seen);

            if ($matches !== []) {
                $results->category($group, $matches);
            }
        }

        return $results;
    }

    /**
     * @param  list<AdminSearchEntryData>  $entries
     * @param  array<string, true>  $seen  destinations already listed, so one never appears twice
     * @return list<GlobalSearchResult>
     */
    private function matches(array $entries, string $query, array &$seen): array
    {
        $matches = array_values(array_filter($entries, fn (AdminSearchEntryData $entry): bool => $entry->matches($query)));

        // A stable sort, so entries of equal rank keep the order they are listed in (General settings first).
        usort($matches, fn (AdminSearchEntryData $first, AdminSearchEntryData $second): int => $first->rank($query) <=> $second->rank($query));

        $results = [];
        foreach ($matches as $entry) {
            if (isset($seen[$entry->url])) {
                continue;
            }

            $seen[$entry->url] = true;
            $results[] = new GlobalSearchResult(title: $entry->label, url: $entry->url);

            if (count($results) === self::GROUP_LIMIT) {
                break;
            }
        }

        return $results;
    }
}
