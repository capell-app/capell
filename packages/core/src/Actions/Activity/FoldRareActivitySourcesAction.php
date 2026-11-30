<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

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
 * Only days before today are folded, because today's counts are still growing. Each day is folded
 * in its own transaction: its rare rows are locked and removed, and only the arrivals of the rows
 * that transaction removed are added to the other row, so a fold that met another never counts
 * an arrival twice. Running it again changes nothing, because the rows it folds are gone and the
 * other row is never folded. The nightly rollup runs it under {@see ActivityMaintenanceLock}.
 */
final class FoldRareActivitySourcesAction
{
    public const int MIN_COUNT_PER_DAY = 3;

    /** Folds every closed day's rare names. Returns the number of names folded. */
    public function execute(): int
    {
        $days = ActivitySourceDay::query()
            ->where('day', '<', CarbonImmutable::now('UTC')->toDateString())
            ->where('count', '<', self::MIN_COUNT_PER_DAY)
            ->where('source_key', '!=', ActivitySource::OTHER)
            ->distinct()
            ->orderBy('day')
            ->pluck('day')
            ->map(static fn (mixed $day): string => $day instanceof DateTimeInterface ? $day->format('Y-m-d') : substr((string) $day, 0, 10))
            ->unique()
            ->values()
            ->all();
        $folded = 0;

        foreach ($days as $day) {
            ActivityMaintenanceLock::assertStillHeld();

            $folded += DB::transaction(fn (): int => $this->foldDay($day));
        }

        return $folded;
    }

    private function foldDay(string $day): int
    {
        $rows = ActivitySourceDay::query()
            ->where('day', $day)
            ->where('count', '<', self::MIN_COUNT_PER_DAY)
            ->where('source_key', '!=', ActivitySource::OTHER)
            ->lockForUpdate()
            ->toBase()
            ->get(['id', 'site_id', 'language', 'source_type', 'count']);

        if ($rows->isEmpty()) {
            return 0;
        }

        $ids = $rows->map(static fn (object $row): int => (int) data_get($row, 'id'))->all();
        $removed = ActivitySourceDay::query()->whereIn('id', $ids)->delete();
        // A row another process removed or folded meanwhile was not removed here, so its
        // arrivals are not added again. The day is left for the next rollup.
        throw_if($removed !== count($ids), RuntimeException::class, sprintf('The arrival sources of %s changed while they were being counted, so none of them were folded. The next rollup folds them.', $day));

        $groups = [];

        foreach ($rows as $row) {
            $identity = [
                'site_id' => (int) data_get($row, 'site_id'),
                'language' => (string) data_get($row, 'language'),
                'day' => $day,
                'source_type' => (string) data_get($row, 'source_type'),
            ];
            $key = implode("\0", $identity);
            $groups[$key] ??= ['identity' => $identity, 'count' => 0];
            $groups[$key]['count'] += (int) data_get($row, 'count');
        }

        foreach ($groups as ['identity' => $identity, 'count' => $count]) {
            $other = ActivitySourceDay::query()->where($identity)->where('source_key', ActivitySource::OTHER);

            if ((clone $other)->exists()) {
                $other->increment('count', $count);
            } else {
                ActivitySourceDay::query()->create([...$identity, 'source_key' => ActivitySource::OTHER, 'count' => $count]);
            }
        }

        return count($ids);
    }
}
