<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\MetricCollectionRun;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * How long the raw activity is kept, and so which days can still be rolled up from it.
 *
 * The raw buckets and the visitor markers are pruned by whole UTC days. A day the prune has
 * removed has lost its raw rows, so rolling it up again would replace its stored daily totals
 * with nothing. The rollups ask {@see self::bucketRollupRefusal()} or
 * {@see self::visitorRollupRefusal()} first and keep the stored totals when it refuses.
 *
 * A day is rolled up only once it is over, because views still arriving would be missed and the
 * prune would then remove them as counted. A run that started before its day was over, made
 * before this rule, counted part of the day: {@see self::countedWholeDay()} treats it as
 * unfinished, so the nightly catch-up counts the day again and the prunes keep its raw rows
 * until it has.
 *
 * The first rollup of a day is never refused, so the days held at an upgrade and a night that
 * failed can still be rolled up from what is left. A day already rolled up is recomputed only
 * while its raw rows are all held, whatever its age, which still allows a correction such as a
 * recount after bots are filtered out. A rollup from the raw buckets records the day's earliest
 * bucket in its watermark, so a day whose start has been pruned since, such as the day an earlier
 * prune cut through at an upgrade, is refused too. A day that held nothing when it was rolled up
 * loses nothing by being counted again, so it is never refused, whatever its age.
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

    public function __construct(private ActivitySettingsReader $settings) {}

    /**
     * The watermark a rollup from the raw buckets records: the day's earliest and latest bucket,
     * or `:empty` for a day with none.
     */
    public static function bucketWatermark(string $prefix, ?string $earliest, ?string $latest): string
    {
        return $prefix . ':' . ($earliest === null || $latest === null ? 'empty' : $earliest . '|' . $latest);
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
            ->get(['day', 'status', 'started_at', 'source_watermark'])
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

        if ($recordedEarliest instanceof CarbonImmutable) {
            // The bucket the rollup counted first is gone, so the day's start has been pruned.
            $partial = $earliestNow->greaterThan($recordedEarliest);
        } else {
            // A rollup from before the earliest bucket was recorded cannot say. The prune used to
            // remove the raw buckets up to a time of day, so the oldest day held may have lost
            // its start.
            $partial = $day === $this->earliestBucket()?->toDateString();
        }

        return $partial
            ? 'Not rolled up again, because raw activity buckets from the start of the day have been pruned since it was rolled up. Its stored daily totals were kept.'
            : null;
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
     * Whether a completed run counted its whole day: it started once the UTC day was over. A run
     * started earlier, which only a rollup made before open days were refused can be, missed what
     * arrived after it.
     *
     * The rollups write their start in UTC, and the model reads it back in the application's
     * timezone, so the stored value is compared as UTC.
     */
    private static function countedWholeDay(MetricCollectionRun $run): bool
    {
        $startedAt = $run->getRawOriginal('started_at');

        return $run->status === MetricCollectionRunStatus::Completed
            && is_string($startedAt)
            && CarbonImmutable::parse($startedAt, 'UTC')->greaterThanOrEqualTo(CarbonImmutable::parse($run->day->format('Y-m-d'), 'UTC')->addDay());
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
