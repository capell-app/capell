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
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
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

    protected $hidden = true;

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
        ActivityMaintenanceUpgrade $upgrade,
    ): int {
        try {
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

            // While collection is paused nothing new is recorded, but the days already held are
            // still counted, so the prunes can remove them.
            $collecting = $settings->collectionEnabled();

            if (! $collecting) {
                $this->info('Activity collection is paused, so only the activity already recorded is rolled up.');
            }

            // The prunes take the same lock, so none removes a day while it is being counted.
            return $lock->run(fn (): int => $this->rollUp($collectors, $rollup, $subjects, $sources, $retention, $upgrade, $day, $dayGiven, $collecting));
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
        ActivityMaintenanceUpgrade $upgrade,
        string $day,
        bool $dayGiven,
        bool $collecting,
    ): int {
        $collectors->register(ActivityBucketsDailyMetricsCollector::class);
        $collectors->register(ActivityVisitorsDailyMetricsCollector::class);

        // Until the activity held from before this release is settled, every held day is counted
        // again first, whatever day was asked for.
        $upgrading = ! $upgrade->isComplete();
        $enabledScopes = $collecting ? $this->enabledScopes() : [];
        $days = $dayGiven && ! $upgrading
            ? [$day => self::ROLLUPS]
            : $this->daysToRollUp(
                $collecting || $dayGiven ? $day : null,
                $upgrading || ! $collecting ? CarbonImmutable::now('UTC')->startOfDay() : CarbonImmutable::parse($day, 'UTC')->startOfDay(),
                $retention,
            );
        $points = 0;
        $subjectRows = 0;
        $failures = [];

        // A day that fails is reported and the rest still run, so one bad day never stops
        // the nights after it.
        foreach ($days as $rollupDay => $rollups) {
            $metricCollectors = array_values(array_diff($rollups, [self::SUBJECTS]));

            try {
                $dayScopes = $metricCollectors === [] ? [] : $this->scopes($rollupDay, $enabledScopes, $retention);

                // A day with no site to count and nothing held has nothing to roll up or prune.
                if ($dayScopes !== []) {
                    $points += $rollup->execute(day: $rollupDay, scopes: $dayScopes, collectorKeys: $metricCollectors);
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

        if ($upgrading && $failures === []) {
            $partialDays = $upgrade->cutDays();
            $upgrade->record($partialDays, array_keys($days));
            $this->info(sprintf(
                'Counted again the %d day(s) of activity held from before this release, so the prunes can run.%s',
                count($days),
                $partialDays === [] ? '' : sprintf(' The prune before this release removed part of %s, so the saved daily totals higher than the activity still held were kept, and no page trends against those days.', implode(', ', $partialDays)),
            ));
        }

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
     * The day asked for, when given, with every rollup, and any day before $before whose raw
     * activity is still held but which has no run of one of the rollups that counted the whole
     * day, with just the ones it lacks: the days held at an upgrade, a night whose rollup failed,
     * a day rolled up before it was over, or a visitor day rolled up before the site figure
     * existed. The prunes refuse those days until they are done. A rollup the day already has is
     * not run again, so the catch-up never meets the refusal to recompute a day whose raw rows
     * are going. A day older than the daily-count retention is left out: its counts would be
     * removed the same night.
     *
     * @return array<string, list<string>>
     */
    private function daysToRollUp(?string $day, CarbonImmutable $before, ActivityRawRetention $retention): array
    {
        $from = $retention->rollupCutoff()->toDateString();
        $heldBucketDays = array_values(array_filter($retention->heldBucketDays($before), static fn (string $held): bool => $held >= $from));
        $heldVisitorDays = array_values(array_filter($this->days(ActivityVisitor::query()
            ->where('day', '<', $before->toDateString())
            ->distinct()
            ->pluck('day')
            ->all()), static fn (string $held): bool => $held >= $from));
        $days = $day === null ? [] : [$day => self::ROLLUPS];

        foreach ([
            self::BUCKETS => [$heldBucketDays, null],
            self::SUBJECTS => [$heldBucketDays, null],
            self::VISITORS => [$heldVisitorDays, ActivityVisitorsDailyMetricsCollector::WATERMARK_PREFIX],
        ] as $rollup => [$heldDays, $watermarkPrefix]) {
            [$owner, $collector] = explode(':', $rollup, 2);

            foreach (array_diff($heldDays, $retention->wholeDaysCounted($owner, $collector, $heldDays, $watermarkPrefix)) as $missing) {
                $days[$missing] = array_values(array_unique([...$days[$missing] ?? [], $rollup]));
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

            // An unsupported run counted nothing, so the day is no more counted than after a failure.
            if ($latest instanceof MetricCollectionRun && in_array($latest->status, [MetricCollectionRunStatus::Failed, MetricCollectionRunStatus::Unsupported], true)) {
                $failures[] = sprintf('%s %s: %s', $day, $collector, $latest->error_summary ?? 'the rollup failed.');
            }
        }

        return $failures;
    }

    /**
     * What to count for the day: every site and language its raw activity holds, whether or not
     * the site is enabled now or still offers the language, and, while collection is on, every
     * language of each enabled site, so a quiet day is stored as none.
     *
     * @param  list<MetricScopeData>  $enabledScopes
     * @return list<MetricScopeData>
     */
    private function scopes(string $day, array $enabledScopes, ActivityRawRetention $retention): array
    {
        $pairs = array_values(array_unique([...$retention->heldBucketScopes($day), ...$retention->heldVisitorScopes($day)]));
        $siteIds = array_values(array_unique(array_map(static fn (string $pair): int => (int) explode(':', $pair, 2)[0], $pairs)));
        $uuids = $siteIds === [] ? [] : Site::withTrashed()->whereIn('id', $siteIds)->pluck('uuid', 'id')->all();
        $scopes = [];

        foreach ($enabledScopes as $scope) {
            $scopes[$scope->key()] = $scope;
        }

        foreach ($pairs as $pair) {
            [$siteId, $language] = explode(':', $pair, 2);
            $uuid = $uuids[(int) $siteId] ?? null;

            // A site removed for good takes its activity with it, so every held row has a site.
            if (! is_string($uuid)) {
                continue;
            }

            foreach ([MetricScopeData::siteLanguage($uuid, $language, 'UTC'), MetricScopeData::site($uuid, 'UTC')] as $scope) {
                $scopes[$scope->key()] = $scope;
            }
        }

        return array_values($scopes);
    }

    /** @return list<MetricScopeData> */
    private function enabledScopes(): array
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
