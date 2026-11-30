<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * How long the raw activity is kept, and so which days can still be rolled up from it.
 *
 * The raw buckets and the visitor markers are pruned by whole UTC days. A day the prune has
 * removed has lost its raw rows, so rolling it up again would replace its stored daily totals
 * with nothing. The rollups ask {@see self::bucketRollupRefusal()} or
 * {@see self::visitorRollupRefusal()} first and keep the stored totals when it refuses.
 *
 * A day is rolled up only once it is over, because views still arriving would be missed and the
 * prune would then remove them as counted. A run proves it counted the whole day only by the
 * collection start it records before reading anything ({@see self::countedWholeDay()}). A run
 * from before that was recorded proves nothing, so the nightly catch-up counts its day again and
 * the prunes keep its raw rows until it has. A completed run also counted every site and
 * language the day holds, as the collectors refuse to count part of a day's rows.
 *
 * The first rollup of a day is never refused, so the days held at an upgrade and a night that
 * failed can still be rolled up from what is left. A day already rolled up is recomputed only
 * while its raw rows are all held, whatever its age, which still allows a correction such as a
 * recount after bots are filtered out. A rollup from the raw buckets records the day's earliest
 * bucket in its watermark, so a day whose start has been pruned since, such as the day an earlier
 * prune cut through at an upgrade, is refused too. A day that held nothing when it was rolled up
 * loses nothing by being counted again, so it is never refused, whatever its age. The oldest day
 * held at the upgrade, whose saved totals were kept ({@see ActivityMaintenanceUpgrade}), is
 * never counted again from the raw buckets.
 *
 * A day older than the daily-count retention needs no proof: its daily counts are removed with
 * that retention, so the catch-up does not count it again and the prunes remove its raw rows.
 *
 * The rollups and prunes run one at a time under {@see ActivityMaintenanceLock}, so nothing is
 * removed between these checks and the count that follows them.
 */
final readonly class ActivityRawRetention
{
    public const int MIN_BUCKET_DAYS = 1;

    public const int MAX_BUCKET_DAYS = 7;

    public const int MIN_VISITOR_DAYS = 14;

    public const int MAX_VISITOR_DAYS = 400;

    /** The range a rollup records for a day whose saved totals were kept rather than counted again. */
    public const string FLOORED = 'floored';

    public function __construct(private ActivitySettingsReader $settings) {}

    /**
     * The watermark a rollup from the raw buckets records: the day's earliest and latest bucket,
     * or `:empty` for a day with none, marked `floored` when a total saved before was kept
     * because it is higher than the raw buckets still held.
     */
    public static function bucketWatermark(string $prefix, ?string $earliest, ?string $latest, bool $floored = false): string
    {
        if ($earliest === null || $latest === null) {
            return $prefix . ':' . ($floored ? self::FLOORED : 'empty');
        }

        return $prefix . ':' . $earliest . '|' . $latest . ($floored ? '|' . self::FLOORED : '');
    }

    /** Why the day cannot be rolled up yet, or null once it is over. */
    public static function openDayRefusal(string $day): ?string
    {
        return $day >= CarbonImmutable::now('UTC')->toDateString()
            ? sprintf('%s is not over yet, so it was not rolled up: views still arriving would be missed. The nightly rollup counts it once it is over.', $day)
            : null;
    }

    public function bucketDays(?int $override = null): int
    {
        return max(self::MIN_BUCKET_DAYS, min(self::MAX_BUCKET_DAYS, $override ?? $this->settings->retentionDays()));
    }

    /** The first UTC day whose raw buckets the prune keeps. Every earlier day is removed whole. */
    public function bucketCutoff(?int $days = null): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays($this->bucketDays($days))->startOfDay();
    }

    public function visitorDays(?int $override = null): int
    {
        return max(self::MIN_VISITOR_DAYS, min(self::MAX_VISITOR_DAYS, $override ?? $this->settings->visitorRetentionDays()));
    }

    /** The first UTC day whose visitor markers the prune keeps. Every earlier day is removed whole. */
    public function visitorCutoff(?int $days = null): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays($this->visitorDays($days))->startOfDay();
    }

    /**
     * The first UTC day whose daily counts the daily-count prune keeps. An earlier day loses them
     * whatever happens to its raw rows, so it needs no proof that it was counted.
     */
    public function rollupCutoff(): CarbonImmutable
    {
        return PruneMetricDailyRollupsAction::cutoff();
    }

    /**
     * The days among $days that may lose their raw rows: older than the daily-count retention,
     * or counted whole by a completed run of each rollup in $rollups, given as
     * [owner, collector, watermark prefix or null].
     *
     * @param  array<int, string>  $days
     * @param  list<array{0: string, 1: string, 2: ?string}>  $rollups
     * @return list<string>
     */
    public function prunableDays(array $days, array $rollups): array
    {
        $cutoff = $this->rollupCutoff()->toDateString();
        $expired = array_values(array_filter($days, static fn (string $day): bool => $day < $cutoff));
        $counted = array_values(array_diff($days, $expired));

        foreach ($rollups as [$owner, $collector, $prefix]) {
            $counted = $this->wholeDaysCounted($owner, $collector, $counted, $prefix);
        }

        return [...$expired, ...$counted];
    }

    /**
     * Each site and language with raw buckets on the day, as "site id:language".
     *
     * @return list<string>
     */
    public function heldBucketScopes(string $day): array
    {
        $start = CarbonImmutable::parse($day, 'UTC')->startOfDay();

        return $this->scopePairs(ActivityBucket::query()
            ->where('bucket_started_at', '>=', $start)
            ->where('bucket_started_at', '<', $start->addDay()));
    }

    /**
     * Each site and language with visitor markers on the day, as "site id:language".
     *
     * @return list<string>
     */
    public function heldVisitorScopes(string $day): array
    {
        // The day column can hold a time on some databases, so the end is the next day.
        return $this->scopePairs(ActivityVisitor::query()
            ->where('day', '>=', $day)
            ->where('day', '<', CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()));
    }

    /**
     * The days among $days with a completed run of the rollup that counted the whole day, and,
     * when $watermarkPrefix is given, whose watermark starts with it. The prunes remove a day's
     * raw rows only once it has one, and the nightly catch-up rolls up again a held day that has
     * none.
     *
     * @param  array<int, string>  $days
     * @return list<string>
     */
    public function wholeDaysCounted(string $ownerPackage, string $collectorKey, array $days, ?string $watermarkPrefix = null): array
    {
        if ($days === []) {
            return [];
        }

        $counted = MetricCollectionRun::query()
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->whereDate('day', '>=', min($days))
            ->whereDate('day', '<=', max($days))
            ->get(['day', 'status', 'collection_started_at', 'source_watermark'])
            ->filter(static fn (MetricCollectionRun $run): bool => self::countedWholeDay($run)
                && ($watermarkPrefix === null || str_starts_with((string) $run->source_watermark, $watermarkPrefix . ':')))
            ->map(static fn (MetricCollectionRun $run): string => $run->day->format('Y-m-d'))
            ->unique()
            ->all();

        return array_values(array_intersect($days, $counted));
    }

    /**
     * Why a rollup from the raw buckets must not count the day, or null when it may: the day is
     * not over, or it was rolled up from rows that are no longer all held.
     */
    public function bucketRollupRefusal(string $day, string $ownerPackage, string $collectorKey): ?string
    {
        $open = self::openDayRefusal($day);

        if ($open !== null) {
            return $open;
        }

        $rolledUp = $this->latestCompletedRun($day, $ownerPackage, $collectorKey);

        if (! $rolledUp instanceof MetricCollectionRun || $this->wasEmpty($rolledUp)) {
            return null;
        }

        $dayStart = CarbonImmutable::parse($day, 'UTC')->startOfDay();
        $earliestNow = $this->earliestBucket($dayStart, $dayStart->addDay());

        if (! $earliestNow instanceof CarbonImmutable) {
            return $this->goneRefusal($day, $this->bucketCutoff(), $this->bucketDays(), 'activity buckets');
        }

        $recordedEarliest = $this->recordedEarliest($rolledUp);

        // A rollup from before the earliest bucket was recorded cannot say whether the day's start
        // is gone, so it proves nothing either way. The day is counted again, and none of its saved
        // totals falls: see bucketFloor().
        if (! $recordedEarliest instanceof CarbonImmutable) {
            return null;
        }

        // The bucket the rollup counted first is gone, so the day's start has been pruned.
        return $earliestNow->greaterThan($recordedEarliest)
            ? 'Not rolled up again, because raw activity buckets from the start of the day have been pruned since it was rolled up. Its stored daily totals were kept.'
            : null;
    }

    /**
     * The saved totals a recount of the day from the raw buckets must not fall below, by scope
     * key and metric key, or none when the day's latest rollup recorded its earliest bucket.
     *
     * A rollup from before that was recorded may have counted rows a prune has removed since: the
     * prune before this release cut the raw buckets at a time of day. So its totals are kept where
     * they are higher than the recount, and the day is marked partial, as is every later recount
     * of it. Where the recount is higher, it counted what arrived after that rollup read the day,
     * or a site or language that rollup left out, and it is saved.
     *
     * @return array<string, array<string, int>>
     */
    public function bucketFloor(string $day, string $ownerPackage, string $collectorKey): array
    {
        $rolledUp = $this->latestCompletedRun($day, $ownerPackage, $collectorKey);

        if (! $rolledUp instanceof MetricCollectionRun || $this->wasEmpty($rolledUp)) {
            return [];
        }

        if ($this->recordedEarliest($rolledUp) instanceof CarbonImmutable && ! self::wasFloored($rolledUp)) {
            return [];
        }

        $floor = [];

        $dayStart = CarbonImmutable::parse($day, 'UTC')->startOfDay();

        MetricDailyRollup::query()
            ->where('day', '>=', $dayStart->toDateString())
            ->where('day', '<', $dayStart->addDay()->toDateString())
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->whereNotNull('value')
            ->get(['scope_key', 'metric_key', 'value'])
            ->each(static function (MetricDailyRollup $rollup) use (&$floor): void {
                $floor[$rollup->scope_key][$rollup->metric_key] = (int) $rollup->value;
            });

        return $floor;
    }

    /**
     * The days whose latest rollup from the raw buckets kept a saved total higher than the
     * buckets still held, so part of the day was pruned before it was counted again: from $from up
     * to but not including $until.
     *
     * @return list<string>
     */
    public function flooredDays(string $ownerPackage, string $collectorKey, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $floored = [];

        MetricCollectionRun::query()
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->where('day', '>=', $from->toDateString())
            ->where('day', '<', $until->toDateString())
            ->orderBy('id')
            ->get(['day', 'source_watermark'])
            ->each(static function (MetricCollectionRun $run) use (&$floored): void {
                $floored[$run->day->format('Y-m-d')] = self::wasFloored($run);
            });

        $days = array_keys(array_filter($floored));
        sort($days);

        return $days;
    }

    /**
     * The earliest raw bucket held, from $from up to but not including $until when given. Read
     * once per subject type, so each read is a seek on the subject and time index rather than a
     * scan of every bucket.
     */
    public function earliestBucket(?CarbonImmutable $from = null, ?CarbonImmutable $until = null): ?CarbonImmutable
    {
        $earliest = null;

        foreach (ActivityBucketSubjectEnum::cases() as $type) {
            $value = ActivityBucket::query()
                ->where('subject_type', $type)
                ->when($from instanceof CarbonImmutable, static fn ($query) => $query->where('bucket_started_at', '>=', $from))
                ->when($until instanceof CarbonImmutable, static fn ($query) => $query->where('bucket_started_at', '<', $until))
                ->min('bucket_started_at');

            if ($value === null) {
                continue;
            }

            $at = $value instanceof DateTimeInterface ? CarbonImmutable::instance($value)->utc() : CarbonImmutable::parse((string) $value, 'UTC');
            $earliest = $earliest instanceof CarbonImmutable && $earliest->lessThanOrEqualTo($at) ? $earliest : $at;
        }

        return $earliest;
    }

    /**
     * Each UTC day before $before that still holds raw buckets, oldest first. The prune removes
     * every day before its cutoff, so the held days run from the oldest bucket on, and each is
     * checked with an index seek rather than a scan of every bucket.
     *
     * @return list<string>
     */
    public function heldBucketDays(CarbonImmutable $before): array
    {
        $oldest = $this->earliestBucket(until: $before);
        $days = [];

        for ($day = $oldest?->startOfDay(); $day instanceof CarbonImmutable && $day->lessThan($before); $day = $day->addDay()) {
            if ($this->earliestBucket($day, $day->addDay()->min($before)) instanceof CarbonImmutable) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }

    /**
     * Why a rollup from the visitor markers must not count the day, or null when it may: the day
     * is not over, or it was rolled up from markers that are gone. The prune removes markers by
     * whole days, so a day with any marker left has them all.
     */
    public function visitorRollupRefusal(string $day, string $ownerPackage, string $collectorKey): ?string
    {
        $open = self::openDayRefusal($day);

        if ($open !== null) {
            return $open;
        }

        $rolledUp = $this->latestCompletedRun($day, $ownerPackage, $collectorKey);

        if (! $rolledUp instanceof MetricCollectionRun || $this->wasEmpty($rolledUp)) {
            return null;
        }

        // The day column can hold a time on some databases, so the end is the next day.
        $held = ActivityVisitor::query()
            ->where('day', '>=', $day)
            ->where('day', '<', CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString())
            ->exists();

        return $held ? null : $this->goneRefusal($day, $this->visitorCutoff(), $this->visitorDays(), 'visitor markers');
    }

    /**
     * Whether a completed run counted its whole day: it began reading once the UTC day was over.
     * A run that began earlier missed what arrived after it. A run with no collection start was
     * made before it was recorded, when the start a run kept was taken only after it had read the
     * day, so it cannot show this.
     *
     * The rollups write the time in UTC, and the model reads it back in the application's
     * timezone, so the stored value is compared as UTC.
     */
    private static function countedWholeDay(MetricCollectionRun $run): bool
    {
        $startedAt = $run->getRawOriginal('collection_started_at');

        return $run->status === MetricCollectionRunStatus::Completed
            && is_string($startedAt)
            && CarbonImmutable::parse($startedAt, 'UTC')->greaterThanOrEqualTo(CarbonImmutable::parse($run->day->format('Y-m-d'), 'UTC')->addDay());
    }

    private static function wasFloored(MetricCollectionRun $run): bool
    {
        $watermark = (string) $run->source_watermark;

        return str_ends_with($watermark, ':' . self::FLOORED) || str_ends_with($watermark, '|' . self::FLOORED);
    }

    /**
     * @param  Builder<ActivityBucket>|Builder<ActivityVisitor>  $query
     * @return list<string>
     */
    private function scopePairs(Builder $query): array
    {
        return array_values($query
            ->toBase()
            ->select(['site_id', 'language'])
            ->distinct()
            ->get()
            ->map(static fn (object $row): string => data_get($row, 'site_id') . ':' . data_get($row, 'language'))
            ->unique()
            ->all());
    }

    private function recordedEarliest(MetricCollectionRun $run): ?CarbonImmutable
    {
        $watermark = (string) $run->source_watermark;
        $range = substr($watermark, (int) strpos($watermark, ':') + 1);

        return str_contains($range, '|') ? CarbonImmutable::parse(explode('|', $range, 2)[0], 'UTC') : null;
    }

    private function latestCompletedRun(string $day, string $ownerPackage, string $collectorKey): ?MetricCollectionRun
    {
        return MetricCollectionRun::query()
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->whereDate('day', $day)
            ->latest('id')
            ->first();
    }

    private function goneRefusal(string $day, CarbonImmutable $cutoff, int $retentionDays, string $raw): string
    {
        if ($day < $cutoff->toDateString()) {
            return sprintf('Not rolled up again, because the day is older than the %d-day retention of the raw %s and they have been pruned. Its stored daily totals were kept.', $retentionDays, $raw);
        }

        // A lower retention given to the prune once, or a retention lowered and raised again,
        // can have removed days the current setting would keep. The prune removes every day
        // before its cutoff, so nothing on or before the day is held.
        return sprintf('Not rolled up again, because none of the raw %s from the day or earlier are still held. Its stored daily totals were kept.', $raw);
    }

    /** Each rollup from the raw activity records an `:empty` watermark for a day it found no rows for. */
    private function wasEmpty(MetricCollectionRun $run): bool
    {
        return str_ends_with((string) $run->source_watermark, ':empty');
    }
}
