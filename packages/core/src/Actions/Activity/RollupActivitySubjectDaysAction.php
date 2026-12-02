<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Support\Activity\ActivityNotFoundCounts;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Rolls one UTC day of raw page-view and click buckets into a daily count per page and per
 * click name, so the top pages, trending pages and top clicks can cover a year while the raw
 * buckets are kept for a few days at most.
 *
 * What is kept is allow-listed. Page views, click names and not-found paths are kept (a
 * not-found path has already passed {@see ActivityNotFoundSubject}). A search term is free text
 * a visitor typed and may hold personal data, so it never outlives the raw buckets.
 *
 * Each site, language and kind keeps at most {@see self::MAX_SUBJECTS_PER_DAY} names a day, the
 * busiest first. The rest count under {@see ActivitySource::OTHER}, so the day's total stays true.
 *
 * Running a day again gives the same rows: the counts are written, never added to, and a name
 * the day no longer holds is removed. A day that is not over is refused, and so is a day already
 * rolled up whose buckets the prune has removed, so its stored rows are kept
 * ({@see ActivityRawRetention}).
 */
final class RollupActivitySubjectDaysAction
{
    public const string OWNER_PACKAGE = 'capell-app/core';

    public const string COLLECTOR_KEY = 'activity-subjects';

    /** The most names one site, language and kind keeps in a day, as for arrival sources. */
    public const int MAX_SUBJECTS_PER_DAY = ActivitySource::MAX_NAMES_PER_DAY;

    /** @var list<ActivityBucketSubjectEnum> */
    public const array SUBJECT_TYPES = [ActivityBucketSubjectEnum::PageView, ActivityBucketSubjectEnum::Click, ActivityBucketSubjectEnum::NotFound];

    public function __construct(
        private readonly StoreMetricCollectionRunAction $storeRun,
        private readonly ActivityRawRetention $retention,
    ) {}

    /** Identifies what a run of this rollup keeps, so a change to the rules shows in its runs. */
    public static function definitionHash(): string
    {
        return hash('sha256', implode('|', [
            self::COLLECTOR_KEY,
            ActivityNotFoundCounts::class,
            ...array_map(static fn (ActivityBucketSubjectEnum $type): string => $type->value, self::SUBJECT_TYPES),
            (string) self::MAX_SUBJECTS_PER_DAY,
            ActivitySource::OTHER,
        ]));
    }

    /**
     * Rolls up the day and records the run the bucket prune checks for. Returns the number of
     * rows written.
     */
    public function execute(string $day): int
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');

        throw_if(! $start instanceof CarbonImmutable || $start->format('Y-m-d') !== $day, InvalidArgumentException::class, 'Activity rollup day must use YYYY-MM-DD.');

        $startedAt = CarbonImmutable::now('UTC');
        $refusal = $this->retention->bucketRollupRefusal($day, self::OWNER_PACKAGE, self::COLLECTOR_KEY);

        if ($refusal !== null) {
            $this->storeRun->execute(
                day: $day,
                ownerPackage: self::OWNER_PACKAGE,
                collectorKey: self::COLLECTOR_KEY,
                definitionHash: self::definitionHash(),
                status: MetricCollectionRunStatus::Failed,
                startedAt: $startedAt,
                completedAt: CarbonImmutable::now('UTC'),
                errorSummary: $refusal,
            );

            throw new RuntimeException($refusal);
        }

        try {
            [$written, $watermark, $checksum] = DB::transaction(fn (): array => $this->rollup($day, $start, $start->addDay()));
        } catch (Throwable $throwable) {
            $this->storeRun->execute(
                day: $day,
                ownerPackage: self::OWNER_PACKAGE,
                collectorKey: self::COLLECTOR_KEY,
                definitionHash: self::definitionHash(),
                status: MetricCollectionRunStatus::Failed,
                startedAt: $startedAt,
                completedAt: CarbonImmutable::now('UTC'),
                errorSummary: mb_substr($throwable->getMessage(), 0, 1000),
            );

            throw $throwable;
        }

        $this->storeRun->execute(
            day: $day,
            ownerPackage: self::OWNER_PACKAGE,
            collectorKey: self::COLLECTOR_KEY,
            definitionHash: self::definitionHash(),
            status: MetricCollectionRunStatus::Completed,
            startedAt: $startedAt,
            completedAt: CarbonImmutable::now('UTC'),
            sourceWatermark: $watermark,
            sourceChecksum: $checksum,
            // Taken before the refusal check and the read, so it shows whether the day was over.
            collectionStartedAt: $startedAt,
        );

        return $written;
    }

    /**
     * @return array{0: int, 1: string, 2: string} the rows written, the day's bucket range, and
     *                                             a checksum of the day's stored rows
     */
    private function rollup(string $day, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $types = array_map(static fn (ActivityBucketSubjectEnum $type): string => $type->value, self::SUBJECT_TYPES);
        $raw = [];

        $rows = ActivityBucket::query()
            ->whereIn('subject_type', array_values(array_diff($types, [ActivityBucketSubjectEnum::NotFound->value])))
            ->where('bucket_started_at', '>=', $start)
            ->where('bucket_started_at', '<', $end)
            ->select(['site_id', 'language', 'subject_type', 'subject_key'])
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('site_id', 'language', 'subject_type', 'subject_key')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $scope = $this->scopeKey($row);
            $raw[$scope][(string) data_get($row, 'subject_key')] = (int) data_get($row, 'total_count');
        }

        $notFound = ActivityBucket::query()
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
            ->where('bucket_started_at', '>=', $start)
            ->where('bucket_started_at', '<', $end)
            ->select(['site_id', 'language', 'subject_key', 'count as total_count', 'bucket_started_at as last_seen_at'])
            ->toBase();

        foreach (ActivityNotFoundCounts::query($notFound, perLanguage: true)->get() as $row) {
            $scope = implode("\0", [(string) $row->site_id, (string) $row->language, ActivityBucketSubjectEnum::NotFound->value]);
            $path = (string) ($row->current_path ?? $row->subject_key);
            $raw[$scope][$path] = ($raw[$scope][$path] ?? 0) + (int) $row->total_count;
        }

        $storedScopes = ActivitySubjectDay::query()
            ->where('day', $day)
            ->whereIn('subject_type', $types)
            ->select(['site_id', 'language', 'subject_type'])
            ->distinct()
            ->toBase()
            ->get()
            ->map(fn (object $row): string => $this->scopeKey($row))
            ->all();

        $written = 0;

        // A scope the day no longer holds, such as a site whose views were all bots now filtered
        // out, has its rows removed.
        foreach (array_unique([...array_keys($raw), ...$storedScopes]) as $scope) {
            $counts = $raw[$scope] ?? [];
            [$siteId, $language, $type] = explode("\0", (string) $scope, 3);
            $capped = $this->capped($counts);
            $existing = ActivitySubjectDay::query()
                ->where('day', $day)
                ->where('site_id', (int) $siteId)
                ->where('language', $language)
                ->where('subject_type', $type);

            (clone $existing)->whereNotIn('subject_key', array_map(strval(...), array_keys($capped)))->delete();

            if ($capped === []) {
                continue;
            }

            ActivitySubjectDay::query()->upsert(
                array_map(static fn (string|int $key, int $count): array => [
                    'day' => $day,
                    'site_id' => (int) $siteId,
                    'language' => $language,
                    'subject_type' => $type,
                    'subject_key' => (string) $key,
                    'count' => $count,
                ], array_keys($capped), $capped),
                ['day', 'site_id', 'language', 'subject_type', 'subject_key'],
                $type === ActivityBucketSubjectEnum::NotFound->value ? ['subject_key', 'count'] : ['count'],
            );
            $written += count($capped);
        }

        $range = ActivityBucket::query()
            ->whereIn('subject_type', $types)
            ->where('bucket_started_at', '>=', $start)
            ->where('bucket_started_at', '<', $end)
            ->toBase()
            ->selectRaw('MIN(bucket_started_at) AS earliest, MAX(bucket_started_at) AS latest')
            ->first();
        $earliest = data_get($range, 'earliest');
        $latest = data_get($range, 'latest');
        $stored = ActivitySubjectDay::query()
            ->where('day', $day)
            ->orderBy('site_id')
            ->orderBy('language')
            ->orderBy('subject_type')
            ->orderBy('subject_key')
            ->toBase()
            ->get(['site_id', 'language', 'subject_type', 'subject_key', 'count'])
            ->map(static fn (object $row): array => array_values((array) $row))
            ->all();

        return [
            $written,
            // The earliest bucket lets a later recount see that the day's start has been pruned.
            ActivityRawRetention::bucketWatermark('activity-subject', $earliest === null ? null : (string) $earliest, $latest === null ? null : (string) $latest),
            hash('sha256', json_encode($stored, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * The busiest names, ties broken by name so a rerun picks the same ones, with the rest
     * summed under {@see ActivitySource::OTHER}.
     *
     * @param  array<string|int, int>  $counts
     * @return array<string|int, int>
     */
    private function capped(array $counts): array
    {
        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        $kept = array_slice($counts, 0, self::MAX_SUBJECTS_PER_DAY, true);
        $other = array_sum(array_slice($counts, self::MAX_SUBJECTS_PER_DAY, null, true));

        // A click a visitor named other is counted with the rest, not replaced by them.
        if ($other > 0) {
            $kept[ActivitySource::OTHER] = ($kept[ActivitySource::OTHER] ?? 0) + $other;
        }

        return $kept;
    }

    private function scopeKey(object $row): string
    {
        return implode("\0", [
            (string) data_get($row, 'site_id'),
            (string) data_get($row, 'language'),
            (string) data_get($row, 'subject_type'),
        ]);
    }
}
