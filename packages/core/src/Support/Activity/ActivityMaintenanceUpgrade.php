<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Enums\Upgrade\UpgradeStepStatus;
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
 * A day is certified only by a run after the upgrade that began once the day was over and covered
 * every site and language held. Where a saved total is higher than the held buckets now count,
 * the previous prune removed part of the day, so the saved total is kept and the day is recorded
 * as partial: its page and click counts come from what is left, and no page trends against it.
 * Where the count is higher, the previous rollup missed views or a site, and the count is saved.
 */
final readonly class ActivityMaintenanceUpgrade
{
    public const string TYPE = 'maintenance';

    public const string KEY = 'core.activity-counted-days';

    public const string PACKAGE = 'capell-app/core';

    public function __construct(private ActivityRawRetention $retention) {}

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
     * The days whose page and click counts cover only part of the day, as part of their raw
     * buckets was pruned before this release: their latest rollup kept a saved total higher than
     * the buckets still held. Read once every held day has been counted again.
     *
     * @return list<string>
     */
    public function cutDays(): array
    {
        return $this->retention->flooredDays(
            ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE,
            ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY,
            $this->retention->rollupCutoff(),
            CarbonImmutable::now('UTC')->startOfDay(),
        );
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
