<?php

declare(strict_types=1);

namespace Capell\Core\Support\Redirects;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\TableName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Counts a followed redirect: the running total and last-hit time on the URL row, and one
 * per UTC day in {@see RedirectHitDay} for the admin's 30-day chart. Each count is a single
 * atomic statement, so concurrent hits never lose an increment. The daily count is written
 * after the response is sent, and a failure there is reported rather than breaking the
 * redirect. Either write is skipped while its migration has not run yet.
 */
final class PageUrlRedirectHitRecorder
{
    /**
     * Sent by the admin's redirect check, so checking a redirect is not counted as a visit.
     * Anyone can send it; it only stops their own request being counted.
     */
    public const string CHECK_HEADER = 'X-Capell-Redirect-Check';

    /** Whether the daily table exists, once seen; a missing table is checked again on the next hit. */
    private static bool $dailyTableExists = false;

    public function recordHit(PageUrl $pageUrl): void
    {
        if (request()->headers->has(self::CHECK_HEADER)) {
            return;
        }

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

        $pageUrlId = $pageUrl->getKey();
        $day = $now->utc()->toDateString();

        defer(function () use ($pageUrlId, $day): void {
            try {
                $this->recordDailyHit($pageUrlId, $day);
            } catch (Throwable $throwable) {
                report($throwable);
            }
        });
    }

    private function recordDailyHit(mixed $pageUrlId, string $day): void
    {
        $query = RedirectHitDay::query();
        $table = $query->getModel()->getTable();

        if (! self::$dailyTableExists) {
            if (! Schema::hasTable($table)) {
                return;
            }

            self::$dailyTableExists = true;
        }

        // Qualified with the table: PostgreSQL treats a bare `hits` in ON CONFLICT DO UPDATE
        // as ambiguous between the stored row and the excluded one.
        // Built only from the model's table name, wrapped by the grammar; no input reaches it.
        $increment = SqlFragment::raw($query->getQuery()->getGrammar()->wrap($table . '.hits') . ' + 1');

        $query->upsert(
            [['page_url_id' => $pageUrlId, 'day' => $day, 'hits' => 1]],
            ['page_url_id', 'day'],
            ['hits' => $increment->expression()],
        );
    }
}
