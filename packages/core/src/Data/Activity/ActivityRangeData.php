<?php

declare(strict_types=1);

namespace Capell\Core\Data\Activity;

use Capell\Core\Actions\Activity\ReadActivityRangeAction;

/**
 * What Core's counter recorded over a range of whole UTC days, from {@see ReadActivityRangeAction}.
 *
 * Visitor figures are what the daily markers can honestly support. A marker rotates each day, so
 * a person who visits on three days is three visitor-days, and no total of distinct people
 * across days exists. `visitorDays` adds up each day's visitors, and `averageDailyVisitors`
 * divides that by the days in the range. Never label either as a count of people.
 */
final readonly class ActivityRangeData
{
    /**
     * @param  list<array{pageUrlId: int, count: int}>  $topPages
     * @param  list<array{pageUrlId: int, count: int, change: int}>  $trendingPages
     * @param  list<array{pageUrlId: int, name: string, count: int}>  $topClicks
     * @param  list<array{type: string, name: string, count: int}>  $topSources
     * @param  list<array{path: string, count: int}>  $topNotFoundPaths  requested paths answered with the not-found page
     */
    public function __construct(
        public string $firstDay,
        public string $lastDay,
        public int $days,
        public int $pageViews,
        public int $clicks,
        public int $visitorDays,
        public float $averageDailyVisitors,
        public array $topPages,
        public array $trendingPages,
        public array $topClicks,
        public array $topSources,
        public int $notFound = 0,
        public array $topNotFoundPaths = [],
    ) {}
}
