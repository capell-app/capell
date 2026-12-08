<?php

declare(strict_types=1);

namespace Capell\Core\Support\Redirects;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\TableName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Counts a followed redirect: the running total and last-hit time on the URL row, and one
 * per UTC day in {@see RedirectHitDay} for the admin's 30-day chart. Each count is a single
 * atomic statement, so concurrent hits never lose an increment. Either write is skipped while
 * its migration has not run yet.
 */
final class PageUrlRedirectHitRecorder
{
    public function recordHit(PageUrl $pageUrl): void
    {
        if (! Schema::hasColumns(TableName::resolve('page_urls'), ['hit_count', 'last_hit_at'])) {
            return;
        }

        $now = CarbonImmutable::now();

        $pageUrl->newQuery()
            ->whereKey($pageUrl->getKey())
            ->update([
                'hit_count' => DB::raw('hit_count + 1'),
                'last_hit_at' => $now,
            ]);

        $this->recordDailyHit($pageUrl, $now);
    }

    private function recordDailyHit(PageUrl $pageUrl, CarbonImmutable $now): void
    {
        $query = RedirectHitDay::query();

        if (! Schema::hasTable($query->getModel()->getTable())) {
            return;
        }

        $query->upsert(
            [['page_url_id' => $pageUrl->getKey(), 'day' => $now->utc()->toDateString(), 'hits' => 1]],
            ['page_url_id', 'day'],
            ['hits' => DB::raw('hits + 1')],
        );
    }
}
