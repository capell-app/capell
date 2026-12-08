<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Dashboard\Alerts;

use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Models\FailedJob;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\Health\RunHealthCheckAction;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Support\Health\HealthCheckRegistry;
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

    /** A ready job waiting longer than this counts as backlog. */
    public const int BACKLOG_MINUTES = 5;

    public function __construct(private HealthCheckRegistry $registry, private RunHealthCheckAction $runner) {}

    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        if (! $actor instanceof Authorizable || ! CapellAbility::allowsFor($actor, 'View:SiteHealthPage')) {
            return [];
        }

        return [new DashboardAlertData(
            key: 'health',
            title: (string) __('capell-admin::dashboard.alerts.health.title'),
            healthyMessage: (string) __('capell-admin::dashboard.alerts.health.healthy'),
            signals: array_values(array_filter([$this->checks(), $this->failedJobs(), $this->backlog()])),
            sort: 10,
            url: SiteHealthPage::getUrl(),
        )];
    }

    private function checks(): ?DashboardAlertSignalData
    {
        /** @var array{failing: int, critical: int, total: int} $summary */
        $summary = Cache::remember(self::CHECKS_CACHE_KEY, self::CHECKS_CACHE_SECONDS, function (): array {
            $failing = 0;
            $critical = 0;
            $checks = $this->registry->checks();
            foreach ($checks as $check) {
                $result = $this->runner->handle($check->id());
                if ($result->status->failed()) {
                    $failing++;
                    $critical += $result->severity === HealthSeverity::Critical ? 1 : 0;
                }
            }

            return ['failing' => $failing, 'critical' => $critical, 'total' => count($checks)];
        });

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
