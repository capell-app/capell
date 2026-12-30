<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Dashboard\Alerts;

use Capell\Admin\Actions\Diagnostics\BuildSiteHealthReportAction;
use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Models\FailedJob;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\Health\RunHealthCheckAction;
use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Models\Site;
use Capell\Core\Support\Health\HealthCheckRegistry;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Override;
use Throwable;

/**
 * Health card: failing health checks, jobs that failed this week and jobs left waiting in the queue.
 * Only for people who can open Site health, so it never reports a problem the viewer cannot act on.
 */
final readonly class HealthDashboardAlertContributor implements DashboardAlertContributor
{
    public const string CHECKS_CACHE_KEY = 'capell-admin.dashboard-alerts.health-checks';

    public const int CHECKS_CACHE_SECONDS = 300;

    /** For this long a dashboard shows the last result at once, and the checks run again after the page was sent. */
    public const int CHECKS_KEPT_SECONDS = 3600;

    /** A ready job waiting longer than this counts as backlog. */
    public const int BACKLOG_MINUTES = 5;

    public function __construct(private HealthCheckRegistry $registry, private RunHealthCheckAction $runner) {}

    public static function checksCacheKey(?int $siteId): string
    {
        return self::CHECKS_CACHE_KEY . '.' . ($siteId ?? 'none');
    }

    /** Whether the strip can answer this person at once. Somebody who may not see the checks never waits for them. */
    public function hasKeptChecks(?Authenticatable $actor, ?int $siteId = null): bool
    {
        if (! $this->maySeeChecks($actor)) {
            return true;
        }

        return Cache::has(self::checksCacheKey($siteId ?? $this->firstSiteId()));
    }

    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        if (! $this->maySeeChecks($actor)) {
            return [];
        }

        $checks = $this->checks($siteId);

        return [new DashboardAlertData(
            key: 'health',
            title: (string) __('capell-admin::dashboard.alerts.health.title'),
            healthyMessage: trans_choice('capell-admin::dashboard.alerts.health.healthy', $checks['warnings'] ?? 0, ['count' => $checks['warnings'] ?? 0]),
            signals: array_values(array_filter([$this->checksSignal($checks), $this->failedJobs(), $this->backlog()])),
            sort: 10,
            url: SiteHealthPage::getUrl(),
        )];
    }

    private function maySeeChecks(?Authenticatable $actor): bool
    {
        return $actor instanceof Authorizable && CapellAbility::allowsFor($actor, 'View:SiteHealthPage');
    }

    /**
     * The same report as Site health, so the two screens never disagree. Null when a package's
     * part of the report cannot be read; the card then says so and keeps its other lines.
     *
     * @return array{failing: int, warnings: int, critical: int, total: int}|null
     */
    private function checks(?int $siteId): ?array
    {
        $siteId ??= $this->firstSiteId();

        try {
            /** @var array{failing: int, warnings: int, critical: int, total: int} $summary */
            $summary = Cache::flexible(self::checksCacheKey($siteId), [self::CHECKS_CACHE_SECONDS, self::CHECKS_KEPT_SECONDS], function () use ($siteId): array {
                $counts = BuildSiteHealthReportAction::run($siteId)->counts();
                $critical = collect($this->registry->checks())
                    ->map(fn (HealthCheck $check): HealthCheckResultData => $this->runner->handle($check->id()))
                    ->filter(static fn (HealthCheckResultData $result): bool => $result->status->failed() && $result->severity === HealthSeverity::Critical)
                    ->count();

                return ['failing' => $counts['failing'], 'warnings' => $counts['warnings'], 'critical' => $critical, 'total' => array_sum($counts)];
            });
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }

        return $summary;
    }

    /**
     * @param  array{failing: int, warnings: int, critical: int, total: int}|null  $summary
     */
    private function checksSignal(?array $summary): ?DashboardAlertSignalData
    {
        if ($summary === null) {
            return new DashboardAlertSignalData('health-checks', (string) __('capell-admin::dashboard.alerts.health.checks_not_read'), 0, DashboardAlertStateEnum::Unavailable);
        }

        if ($summary['total'] === 0) {
            return null;
        }

        return new DashboardAlertSignalData(
            key: 'health-checks',
            label: trans_choice('capell-admin::dashboard.alerts.health.checks_failing', $summary['failing'], ['count' => $summary['failing']]),
            count: $summary['failing'],
            state: match (true) {
                $summary['critical'] > 0 => DashboardAlertStateEnum::Critical,
                $summary['failing'] > 0 => DashboardAlertStateEnum::Attention,
                default => DashboardAlertStateEnum::Healthy,
            },
        );
    }

    /** The site that Site health opens with. */
    private function firstSiteId(): ?int
    {
        $siteId = SiteAccess::current()->query(Site::class)->orderBy('name')->value('id');

        return is_numeric($siteId) ? (int) $siteId : null;
    }

    private function failedJobs(): ?DashboardAlertSignalData
    {
        try {
            $table = (new FailedJob)->getTable();
            if (! Schema::hasTable($table)) {
                return null;
            }

            $count = FailedJob::query()->where('failed_at', '>=', now()->subDays(7))->count();
        } catch (Throwable) {
            return null;
        }

        return new DashboardAlertSignalData(
            key: 'failed-jobs',
            label: trans_choice('capell-admin::dashboard.alerts.health.failed_jobs', $count, ['count' => $count]),
            count: $count,
            state: $count > 0 ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
        );
    }

    private function backlog(): ?DashboardAlertSignalData
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config('queue.connections.' . $connection . '.driver') : null;
        if ($driver === 'sync') {
            return null;
        }

        if ($driver !== 'database') {
            return new DashboardAlertSignalData('queue-backlog', (string) __('capell-admin::dashboard.alerts.health.backlog_not_measured'), 0, DashboardAlertStateEnum::Unavailable);
        }

        try {
            $queue = Queue::connection(is_string($connection) ? $connection : null);
            $oldest = method_exists($queue, 'creationTimeOfOldestPendingJob') ? $queue->creationTimeOfOldestPendingJob() : null;
            $count = is_int($oldest) && $oldest <= now()->subMinutes(self::BACKLOG_MINUTES)->getTimestamp() && method_exists($queue, 'pendingSize')
                ? (int) $queue->pendingSize()
                : 0;
        } catch (Throwable) {
            return null;
        }

        return new DashboardAlertSignalData(
            key: 'queue-backlog',
            label: trans_choice('capell-admin::dashboard.alerts.health.backlog', $count, ['count' => $count, 'minutes' => self::BACKLOG_MINUTES]),
            count: $count,
            state: $count > 0 ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
        );
    }
}
