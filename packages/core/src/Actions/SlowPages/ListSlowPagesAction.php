<?php

declare(strict_types=1);

namespace Capell\Core\Actions\SlowPages;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Enums\Diagnostics\NotStoredReason;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Support\SlowPages\SlowPageSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The slow pages of the last seven days, worst first. A page that was slow only once stands after those that were slow
 * again, because the first visit after an update is slow everywhere.
 */
final class ListSlowPagesAction
{
    /**
     * @param  int  $leastTimes  Leave out pages that were slow less often than this.
     * @return list<SlowPageData>
     */
    public function handle(?int $limit = null, int $leastTimes = 1): array
    {
        return $this->pages(null, false, $limit, $leastTimes);
    }

    /**
     * The pages of one site, and what belongs to no site, such as the screens of the admin.
     *
     * @return list<SlowPageData>
     */
    public function forSite(?int $siteId, ?int $limit = null): array
    {
        return $this->pages($siteId, true, $limit);
    }

    public function countForSite(?int $siteId): int
    {
        return $this->readable() ? $this->rows($siteId, true)->distinct()->count('subject_key') : 0;
    }

    /** @return list<SlowPageData> */
    private function pages(?int $siteId, bool $ofOneSite, ?int $limit, int $leastTimes = 1): array
    {
        if (! $this->readable()) {
            return [];
        }

        $usual = 'sum(total_ms) * 1.0 / sum(hits)';
        $weeks = $this->rows($siteId, $ofOneSite)
            ->toBase()
            ->select('subject_key')
            ->selectRaw('max(id) as latest_id, sum(hits) as hits, sum(total_ms) as total_ms, max(worst_ms) as worst_ms, sum(database_ms) as database_ms, sum(queries) as queries, sum(repeats) as repeats, max(peak_memory) as peak_memory')
            ->groupBy('subject_key')
            ->when($leastTimes > 1, static fn ($query) => $query->havingRaw('sum(hits) >= ?', [$leastTimes]))
            ->orderByRaw('case when sum(hits) > 1 then 0 else 1 end')
            ->orderByDesc(SqlFragment::raw($usual)->expression())
            ->orderBy('subject_key')
            ->when($limit !== null, static fn ($query) => $query->limit($limit))
            ->get();

        $latest = SlowPageDay::query()->whereIn('id', $weeks->pluck('latest_id'))->get()->keyBy('subject_key');
        $pages = [];

        foreach ($weeks as $week) {
            $row = $latest->get($week->subject_key);

            if ($row instanceof SlowPageDay) {
                $pages[] = $this->page($row, $week);
            }
        }

        return $pages;
    }

    private function page(SlowPageDay $row, object $week): SlowPageData
    {
        $hits = max(1, (int) data_get($week, 'hits'));
        $average = static fn (string $column): int => (int) round((int) data_get($week, $column) / $hits);

        return new SlowPageData(
            key: $row->subject_key,
            kind: SlowPageKind::tryFrom($row->kind) ?? SlowPageKind::Visitor,
            name: $row->name,
            label: $row->label,
            link: $row->link,
            siteId: $row->site_id,
            isUpdate: $row->is_update,
            times: $hits,
            usualMilliseconds: $average('total_ms'),
            worstMilliseconds: (int) data_get($week, 'worst_ms'),
            databaseMilliseconds: $average('database_ms'),
            queries: $average('queries'),
            repeats: $average('repeats'),
            repeatedQuery: $row->repeated_query,
            peakMemory: (int) data_get($week, 'peak_memory'),
            notStored: $row->not_stored === null ? null : NotStoredReason::tryFrom($row->not_stored),
        );
    }

    /** @return Builder<SlowPageDay> */
    private function rows(?int $siteId, bool $ofOneSite): Builder
    {
        return SlowPageDay::query()
            ->where('day', '>=', SlowPageDay::windowStart())
            ->when($ofOneSite, static fn (Builder $query): Builder => $query->where(
                static fn (Builder $query): Builder => $query->whereNull('site_id')->when($siteId !== null, static fn (Builder $query): Builder => $query->orWhere('site_id', $siteId)),
            ));
    }

    private function readable(): bool
    {
        try {
            return SlowPageSettings::enabled() && Schema::hasTable((new SlowPageDay)->getTable());
        } catch (Throwable) {
            // The doctor also runs where the database cannot be reached, and says that in a check of its own.
            return false;
        }
    }
}
