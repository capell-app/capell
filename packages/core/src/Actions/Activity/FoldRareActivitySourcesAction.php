<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Counts a referring site or campaign seen fewer than {@see self::MIN_COUNT_PER_DAY} times in a
 * closed day under {@see ActivitySource::OTHER}, so the year of arrival sources keeps no name
 * that brought only one or two arrivals. The counts have no visitor link, so this counts
 * arrivals, not people: one person arriving three times from a name keeps it.
 *
 * A rare referrer or campaign name is the likeliest to point at one person: a personal site, a
 * private dashboard, a campaign made for one recipient. Kept for a year, it could be matched with
 * other records. A name many visitors share says where traffic comes from and little about anyone.
 *
 * Only days before today are folded, because today's counts are still growing. Running it again
 * changes nothing, because the rows it folds are gone and the other row is never folded.
 */
final class FoldRareActivitySourcesAction
{
    public const int MIN_COUNT_PER_DAY = 3;

    /** Folds every closed day's rare names. Returns the number of names folded. */
    public function execute(): int
    {
        $today = CarbonImmutable::now('UTC')->toDateString();

        return DB::transaction(function () use ($today): int {
            $rare = ActivitySourceDay::query()
                ->where('day', '<', $today)
                ->where('count', '<', self::MIN_COUNT_PER_DAY)
                ->where('source_key', '!=', ActivitySource::OTHER);
            $groups = (clone $rare)
                ->select(['site_id', 'language', 'day', 'source_type'])
                ->selectRaw('SUM(count) AS folded_count')
                ->selectRaw('COUNT(*) AS folded_names')
                ->groupBy('site_id', 'language', 'day', 'source_type')
                ->toBase()
                ->get();
            $folded = 0;

            foreach ($groups as $group) {
                $identity = [
                    'site_id' => (int) data_get($group, 'site_id'),
                    'language' => (string) data_get($group, 'language'),
                    'day' => substr((string) data_get($group, 'day'), 0, 10),
                    'source_type' => (string) data_get($group, 'source_type'),
                ];
                $other = ActivitySourceDay::query()->where($identity)->where('source_key', ActivitySource::OTHER);

                if ((clone $other)->exists()) {
                    $other->increment('count', (int) data_get($group, 'folded_count'));
                } else {
                    ActivitySourceDay::query()->create([
                        ...$identity,
                        'source_key' => ActivitySource::OTHER,
                        'count' => (int) data_get($group, 'folded_count'),
                    ]);
                }

                $folded += (int) data_get($group, 'folded_names');
            }

            (clone $rare)->delete();

            return $folded;
        });
    }
}
