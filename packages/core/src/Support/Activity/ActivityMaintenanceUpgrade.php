<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Enums\Upgrade\UpgradeStepStatus;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Carbon\CarbonImmutable;

/**
 * Settles, once, the raw activity held when the rule that a day is counted whole before it is
 * pruned was installed.
 *
 * The release before it rolled the days up by other rules. Its prune removed the raw buckets up
 * to a time of day, so the oldest day held may have lost its start. Its runs recorded their start
 * only once they had read the day, so a run that began before the day was over can look as if it
 * counted all of it. And it counted only the sites and languages enabled at the time. None of its
 * runs is taken as proof that a day was counted whole, so the first `capell:activity:rollup`
 * after the upgrade counts every held day again before anything else, under the maintenance lock,
 * whether collection is on or off and whichever sites are enabled. Every prune refuses until it
 * has finished without a failure and recorded so here.
 *
 * The oldest held day is counted again only when nothing was saved for it. The previous prune may
 * have cut through it, so counting what is left could replace its saved totals with less. Its
 * page and click counts are new, so they come from what is left, and the day is recorded as
 * partial: no page trends against it.
 */
final readonly class ActivityMaintenanceUpgrade
{
    public const string TYPE = 'maintenance';

    public const string KEY = 'core.activity-counted-days';

    public const string PACKAGE = 'capell-app/core';

    public function __construct(
        private ActivityRawRetention $retention,
        private StoreMetricCollectionRunAction $storeRun,
    ) {}

    public function isComplete(): bool
    {
        return $this->entry() instanceof UpgradeLogEntry;
    }

    /** Why a prune of $what must not run yet, or null once the held activity is settled. */
    public function pruneRefusal(string $what): ?string
    {
        return $this->isComplete()
            ? null
            : sprintf('%s were not pruned, because the activity held from before this release has not been counted again yet. Run capell:activity:rollup, which does that first, and prune once it has finished without a failure.', $what);
    }

    /**
     * The days whose raw buckets were not all held when the activity was settled, so their page
     * and click counts cover only part of the day.
     *
     * @return list<string>
     */
    public function partialBucketDays(): array
    {
        $days = $this->entry()?->metaGet('partial_bucket_days', []);

        return is_array($days) ? array_values(array_filter($days, is_string(...))) : [];
    }

    /**
     * Keeps the saved totals of the oldest held day when the previous prune may have cut through
     * it, and returns it as a partial day. A day whose first bucket is held from its very start
     * was not cut through and is counted again like the rest.
     *
     * @return list<string>
     */
    public function settleCutDay(): array
    {
        $oldest = $this->retention->earliestBucket(until: CarbonImmutable::now('UTC')->startOfDay());

        if (! $oldest instanceof CarbonImmutable || $oldest->equalTo($oldest->startOfDay())) {
            return [];
        }

        $day = $oldest->toDateString();
        $owner = ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE;
        $collector = ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY;
        $saved = MetricCollectionRun::query()
            ->where('owner_package', $owner)
            ->where('collector_key', $collector)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->whereDate('day', $day)
            ->latest('id')
            ->first();

        if ($saved instanceof MetricCollectionRun && $this->retention->wholeDaysCounted($owner, $collector, [$day]) === []) {
            $now = CarbonImmutable::now('UTC');

            $this->storeRun->execute(
                day: $day,
                ownerPackage: $owner,
                collectorKey: $collector,
                definitionHash: $saved->definition_hash,
                status: MetricCollectionRunStatus::Completed,
                startedAt: $now,
                completedAt: $now,
                sourceWatermark: ActivityRawRetention::keptWatermark('activity-bucket'),
                sourceChecksum: $saved->source_checksum,
                collectionStartedAt: $now,
            );
        }

        return [$day];
    }

    /**
     * @param  list<string>  $partialBucketDays
     * @param  list<string>  $countedDays
     */
    public function record(array $partialBucketDays, array $countedDays): void
    {
        $now = CarbonImmutable::now('UTC');

        UpgradeLogEntry::query()->create([
            'type' => self::TYPE,
            'key' => self::KEY,
            'package' => self::PACKAGE,
            'status' => UpgradeStepStatus::Success->value,
            'ran_at' => $now,
            'meta' => [
                'partial_bucket_days' => $partialBucketDays,
                'counted_days' => $countedDays,
            ],
        ]);
    }

    private function entry(): ?UpgradeLogEntry
    {
        return UpgradeLogEntry::query()
            ->where('type', self::TYPE)
            ->where('key', self::KEY)
            ->where('status', UpgradeStepStatus::Success->value)
            ->latest('id')
            ->first();
    }
}
