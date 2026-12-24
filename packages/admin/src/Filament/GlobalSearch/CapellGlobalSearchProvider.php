<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\GlobalSearch;

use Capell\Admin\Actions\Search\BuildActionSearchEntriesAction;
use Capell\Admin\Actions\Search\BuildQuestionSearchEntriesAction;
use Capell\Admin\Actions\Search\BuildScreenSearchEntriesAction;
use Capell\Admin\Actions\Search\BuildSettingsSearchEntriesAction;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Override;

/**
 * The admin search box: the screens in the menu, then Filament's record results (pages, media and
 * the rest), then the settings, the actions and the answers to everyday questions. Only what the
 * person can open is listed, and each group is kept short.
 */
final class CapellGlobalSearchProvider extends DefaultGlobalSearchProvider
{
    public const int GROUP_LIMIT = 5;

    #[Override]
    public function getResults(string $query): GlobalSearchResults
    {
        $records = parent::getResults($query) ?? GlobalSearchResults::make();

        if (trim($query) === '') {
            return $records;
        }

        $results = GlobalSearchResults::make();
        $seen = [];
        $screens = BuildScreenSearchEntriesAction::run();
        $screenUrls = array_column($screens, 'url');
        $matches = $this->matches($screens, $query, $seen);

        if ($matches !== []) {
            $results->category((string) __('capell-admin::palette.search_screens'), $matches);
        }

        foreach ($records->getCategories() as $group => $matches) {
            $results->category($group, $matches);
        }

        foreach ([
            (string) __('capell-admin::palette.search_settings') => BuildSettingsSearchEntriesAction::run(),
            (string) __('capell-admin::palette.search_actions') => BuildActionSearchEntriesAction::run($screenUrls),
        ] as $group => $entries) {
            $matches = $this->matches($entries, $query, $seen);

            if ($matches !== []) {
                $results->category($group, $matches);
            }
        }

        $answers = $this->matches(BuildQuestionSearchEntriesAction::run($screenUrls), $query);

        if ($answers !== []) {
            $results->category((string) __('capell-admin::search_questions.group'), $answers);
        }

        return $results;
    }

    /**
     * @param  list<AdminSearchEntryData>  $entries
     * @param  array<string, true>|null  $seen  destinations already listed, so one never appears twice; null for
     *                                          questions, where several have their answer on the same screen
     * @return list<GlobalSearchResult>
     */
    private function matches(array $entries, string $query, ?array &$seen = null): array
    {
        $matches = array_values(array_filter($entries, fn (AdminSearchEntryData $entry): bool => $entry->matches($query)));

        // A stable sort, so entries of equal rank keep the order they are listed in (General settings first).
        usort($matches, fn (AdminSearchEntryData $first, AdminSearchEntryData $second): int => $first->rank($query) <=> $second->rank($query));

        $results = [];
        foreach ($matches as $entry) {
            if (isset($seen[$entry->url])) {
                continue;
            }

            if ($seen !== null) {
                $seen[$entry->url] = true;
            }

            $results[] = new GlobalSearchResult(title: $entry->label, url: $entry->url, details: $entry->details());

            if (count($results) === self::GROUP_LIMIT) {
                break;
            }
        }

        return $results;
    }
}
