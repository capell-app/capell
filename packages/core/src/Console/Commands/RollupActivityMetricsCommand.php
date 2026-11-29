<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Activity\FoldRareActivitySourcesAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Actions\Metrics\RollupDailyMetricsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\Site;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RollupActivityMetricsCommand extends Command
{
    protected $signature = 'capell:activity:rollup {--day= : Site-local day to roll up in Y-m-d format}';

    protected $description = 'Roll up privacy-safe activity buckets into daily metrics.';

    public function handle(
        ActivitySettingsReader $settings,
        MetricCollectorRegistry $collectors,
        RollupDailyMetricsAction $rollup,
        RollupActivitySubjectDaysAction $subjects,
        FoldRareActivitySourcesAction $sources,
    ): int {
        try {
            if (! $settings->collectionEnabled()) {
                $this->info('Activity collection is disabled; no buckets were rolled up.');

                return self::SUCCESS;
            }

            $collectors->register(ActivityBucketsDailyMetricsCollector::class);
            $collectors->register(ActivityVisitorsDailyMetricsCollector::class);
            $dayOption = $this->option('day');
            $dayGiven = is_string($dayOption) && $dayOption !== '';
            $day = $dayGiven
                ? $dayOption
                : CarbonImmutable::now('UTC')->subDay()->toDateString();
            $scopes = $this->scopes();
            $days = $dayGiven ? [$day] : $this->daysToRollUp($day);
            $points = 0;
            $subjectRows = 0;
            $failures = [];

            // A day that fails is reported and the rest still run, so one bad day never stops
            // the nights after it.
            foreach ($days as $rollupDay) {
                try {
                    $points += $rollup->execute(
                        day: $rollupDay,
                        scopes: $scopes,
                        collectorKeys: [
                            ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE . ':' . ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY,
                            ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE . ':' . ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY,
                        ],
                    );
                    $subjectRows += $subjects->execute($rollupDay);
                } catch (Throwable $throwable) {
                    $failures[] = sprintf('%s: %s', $rollupDay, $throwable->getMessage());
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
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }
    }

    private static function dayString(mixed $day): string
    {
        return $day instanceof DateTimeInterface ? $day->format('Y-m-d') : substr((string) $day, 0, 10);
    }

    /**
     * The day asked for, and any earlier day whose buckets are still held but which has no
     * completed rollup of its counts or of its pages and clicks, such as the days held when the
     * page and click rollup was added or a night whose rollup failed. The bucket prune refuses
     * those days until both are done.
     *
     * @return list<string>
     */
    private function daysToRollUp(string $day): array
    {
        $heldDays = ActivityBucket::query()
            ->where('bucket_started_at', '<', CarbonImmutable::parse($day, 'UTC')->startOfDay())
            ->select(DB::raw('DATE(bucket_started_at) AS activity_day'))
            ->distinct()
            ->pluck('activity_day')
            ->map(static fn (mixed $held): string => self::dayString($held))
            ->all();
        $missing = [];

        if ($heldDays !== []) {
            foreach ([
                [ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE, ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY],
                [RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY],
            ] as [$owner, $collector]) {
                $done = MetricCollectionRun::query()
                    ->where('owner_package', $owner)
                    ->where('collector_key', $collector)
                    ->where('status', MetricCollectionRunStatus::Completed)
                    ->whereDate('day', '>=', min($heldDays))
                    ->pluck('day')
                    ->map(static fn (mixed $completed): string => self::dayString($completed))
                    ->all();
                $missing = [...$missing, ...array_diff($heldDays, $done)];
            }
        }

        $days = array_values(array_unique([...$missing, $day]));
        sort($days);

        return $days;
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
        }

        return $scopes;
    }
}
