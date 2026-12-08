<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Carbon\CarbonImmutable;

/**
 * The missing addresses visitors reached most over the last 30 days, busiest first, each with
 * the target {@see SuggestRedirectTargetAction} suggests.
 *
 * The counts are Core's not-found counts ({@see ReadActivityRangeAction::notFoundPaths()}),
 * which keep a requested path only when the site itself once published it, such as a deleted
 * page's address ({@see ActivityNotFoundSubject}). An address is left out once anything answers
 * it again: a page, alias or redirect, enabled or not.
 */
final readonly class ListRedirectSuggestionsAction
{
    public const int DAYS = 30;

    public const int LIMIT = 50;

    public function __construct(
        private ReadActivityRangeAction $activity,
        private SuggestRedirectTargetAction $matcher,
    ) {}

    /**
     * @param  list<int>  $siteIds  the sites the caller may see
     * @return list<RedirectSuggestionData>
     */
    public function execute(array $siteIds): array
    {
        $lastDay = CarbonImmutable::now('UTC')->startOfDay();
        $firstDay = $lastDay->subDays(self::DAYS - 1);
        $missing = [];

        foreach (Site::query()->whereKey($siteIds)->with('languages')->get() as $site) {
            foreach ($site->languages as $language) {
                if (! is_string($language->code)) {
                    continue;
                }

                $counts = array_column(
                    $this->activity->notFoundPaths([(int) $site->getKey()], $language->code, $firstDay, $lastDay, self::LIMIT)['paths'],
                    'count',
                    'path',
                );
                $answered = PageUrl::query()
                    ->where('site_id', $site->getKey())
                    ->where('language_id', $language->getKey())
                    ->whereIn('url', array_map(strval(...), array_keys($counts)))
                    ->pluck('url')
                    ->map(static fn (mixed $url): string => mb_strtolower((string) $url))
                    ->all();

                foreach ($counts as $url => $hits) {
                    if (! in_array(mb_strtolower((string) $url), $answered, true)) {
                        $missing[] = [$site, $language, (string) $url, (int) $hits];
                    }
                }
            }
        }

        usort($missing, static fn (array $a, array $b): int => [$b[3], $a[2]] <=> [$a[3], $b[2]]);

        return array_map(
            fn (array $row): RedirectSuggestionData => new RedirectSuggestionData(
                siteId: (int) $row[0]->getKey(),
                languageId: (int) $row[1]->getKey(),
                url: $row[2],
                hits: $row[3],
                targetUrl: $this->matcher->execute($row[0], $row[1], $row[2]),
            ),
            array_slice($missing, 0, self::LIMIT),
        );
    }
}
