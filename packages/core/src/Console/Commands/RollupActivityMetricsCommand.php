<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Activity\FoldRareActivitySourcesAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Actions\Metrics\RollupDailyMetricsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Throwable;

final class RollupActivityMetricsCommand extends Command
{
    private const string BUCKETS = ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE . ':' . ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY;

    private const string VISITORS = ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE . ':' . ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY;

    private const string SUBJECTS = RollupActivitySubjectDaysAction::OWNER_PACKAGE . ':' . RollupActivitySubjectDaysAction::COLLECTOR_KEY;

    /** The rollups made from the raw activity, as owner:collector keys. */
    private const array ROLLUPS = [self::BUCKETS, self::VISITORS, self::SUBJECTS];

    protected $signature = 'capell:activity:rollup {--day= : UTC day to roll up in Y-m-d format}';

    protected $description = 'Roll up privacy-safe activity buckets into daily metrics.';

    public function handle(
        ActivitySettingsReader $settings,
        MetricCollectorRegistry $collectors,
        RollupDailyMetricsAction $rollup,
        RollupActivitySubjectDaysAction $subjects,
        FoldRareActivitySourcesAction $sources,
        ActivityRawRetention $retention,
        ActivityMaintenanceLock $lock,
    ): int {
        try {
            if (! $settings->collectionEnabled()) {
                $this->info('Activity collection is disabled; no buckets were rolled up.');

                return self::SUCCESS;
            }

            $dayOption = $this->option('day');
            $dayGiven = is_string($dayOption) && $dayOption !== '';
            $day = $dayGiven
                ? $dayOption
                : CarbonImmutable::now('UTC')->subDay()->toDateString();
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');

            if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $day) {
                $this->error(sprintf('%s is not a day in YYYY-MM-DD form, so nothing was rolled up.', $day));

                return self::FAILURE;
            }

            $open = ActivityRawRetention::openDayRefusal($day);

            if ($open !== null) {
                $this->error($open);

                return self::FAILURE;
            }

            // The prunes take the same lock, so none removes a day while it is being counted.
            return $lock->run(fn (): int => $this->rollUp($collectors, $rollup, $subjects, $sources, $retention, $day, $dayGiven));
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }
    }

    private function rollUp(
        MetricCollectorRegistry $collectors,
        RollupDailyMetricsAction $rollup,
        RollupActivitySubjectDaysAction $subjects,
        FoldRareActivitySourcesAction $sources,
        ActivityRawRetention $retention,
        string $day,
        bool $dayGiven,
    ): int {
        $collectors->register(ActivityBucketsDailyMetricsCollector::class);
        $collectors->register(ActivityVisitorsDailyMetricsCollector::class);

        $scopes = $this->scopes();
        $days = $dayGiven ? [$day => self::ROLLUPS] : $this->daysToRollUp($day, $retention);
        $points = 0;
        $subjectRows = 0;
        $failures = [];

        // A day that fails is reported and the rest still run, so one bad day never stops
        // the nights after it.
        foreach ($days as $rollupDay => $rollups) {
            $metricCollectors = array_values(array_diff($rollups, [self::SUBJECTS]));

            try {
                if ($metricCollectors !== []) {
                    $points += $rollup->execute(day: $rollupDay, scopes: $scopes, collectorKeys: $metricCollectors);
                    // The metrics rollup records a collector that fails, or refuses a day,
                    // as a failed run and carries on, so its reason is read back here.
                    $failures = [...$failures, ...$this->failedRuns($rollupDay, $metricCollectors)];
                }

            } catch (Throwable $throwable) {
                $failures[] = sprintf('%s: %s', $rollupDay, $throwable->getMessage());
            }

            try {
                if (in_array(self::SUBJECTS, $rollups, true)) {
                    $subjectRows += $subjects->execute($rollupDay);
                }
            } catch (Throwable $throwable) {
                $failures[] = sprintf('%s %s: %s', $rollupDay, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $throwable->getMessage());
            }
        }

        $this->info(sprintf('Rolled up %d activity metric point(s) and %d page and click count(s) over %d day(s).', $points, $subjectRows, count($days)));

        try {
            $this->info(sprintf('Counted %d rare arrival source name(s) as other.', $sources->execute()));
        } catch (Throwable $throwable) {
            $failures[] = 'Arrival sources: ' . $throwable->getMessage();
        }

        foreach ($failures as $failure) {
            $this->error($failure);
        }

        return $failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Each day once, as Y-m-d, whatever the database returned for its date column.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function days(array $values): array
    {
        return array_values(array_unique(array_map($this->dayString(...), $values)));
    }

    private function dayString(mixed $day): string
    {
        return $day instanceof DateTimeInterface ? $day->format('Y-m-d') : substr((string) $day, 0, 10);
    }

    /**
     * The day asked for, with every rollup, and any earlier day whose raw activity is still held
     * but which has no run of one of the rollups that counted the whole day, with just the ones
     * it lacks: the days held when a rollup was added, a night whose rollup failed, a day rolled
     * up before it was over, or a visitor day rolled up before the site figure existed. The
     * prunes refuse those days until they are done. A rollup the day already has is not run
     * again, so the catch-up never meets the refusal to recompute a day whose raw rows are going.
     *
     * @return array<string, list<string>>
     */
    private function daysToRollUp(string $day, ActivityRawRetention $retention): array
    {
        $before = CarbonImmutable::parse($day, 'UTC')->startOfDay();
        $heldBucketDays = $retention->heldBucketDays($before);
        $heldVisitorDays = $this->days(ActivityVisitor::query()
            ->whereDate('day', '<', $before->toDateString())
            ->distinct()
            ->pluck('day')
            ->all());
        $days = [$day => self::ROLLUPS];

        foreach ([
            self::BUCKETS => [$heldBucketDays, null],
            self::SUBJECTS => [$heldBucketDays, null],
            self::VISITORS => [$heldVisitorDays, ActivityVisitorsDailyMetricsCollector::WATERMARK_PREFIX],
        ] as $rollup => [$heldDays, $watermarkPrefix]) {
            [$owner, $collector] = explode(':', $rollup, 2);

            foreach (array_diff($heldDays, $retention->wholeDaysCounted($owner, $collector, $heldDays, $watermarkPrefix)) as $missing) {
                $days[$missing] = [...$days[$missing] ?? [], $rollup];
            }
        }

        ksort($days);

        return $days;
    }

    /**
     * The reason of each rollup whose latest run of the day failed.
     *
     * @param  list<string>  $rollups
     * @return list<string>
     */
    private function failedRuns(string $day, array $rollups): array
    {
        $failures = [];

        foreach ($rollups as $rollup) {
            [$owner, $collector] = explode(':', $rollup, 2);
            $latest = MetricCollectionRun::query()
                ->where('owner_package', $owner)
                ->where('collector_key', $collector)
                ->whereDate('day', $day)
                ->latest('id')
                ->first();

            if ($latest instanceof MetricCollectionRun && $latest->status === MetricCollectionRunStatus::Failed) {
                $failures[] = sprintf('%s %s: %s', $day, $collector, $latest->error_summary ?? 'the rollup failed.');
            }
        }

        return $failures;
    }

    /** @return list<MetricScopeData> */
    private function scopes(): array
    {
        $sites = Site::query()
            ->enabled()
            ->with(['language', 'siteDomains.language'])
            ->get();

        /** @var list<MetricScopeData> $scopes */
        $scopes = [];

        foreach ($sites as $site) {
            foreach ($site->getAllLanguages() as $language) {
                if (! $language instanceof Language) {
                    continue;
                }

                $scopes[] = MetricScopeData::siteLanguage($site->uuid, $language->code, 'UTC');
            }

            $scopes[] = MetricScopeData::site($site->uuid, 'UTC');
        }

        return $scopes;
    }
}
