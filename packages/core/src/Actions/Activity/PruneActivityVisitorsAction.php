<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use DateTimeInterface;
use RuntimeException;

/**
 * Visitor-day rows have their own retention because the dashboard compares the
 * last seven days against the seven before them, and multi-day unique counts
 * cannot be recovered from daily rollups. This cannot reuse the activity bucket
 * prune, whose window is clamped to seven days.
 */
final class PruneActivityVisitorsAction
{
    public function __construct(
        private readonly ActivityRawRetention $retention,
        private readonly ActivityMaintenanceUpgrade $upgrade,
    ) {}

    public function execute(?int $days = null, bool $pretend = false): int
    {
        $cutoff = $this->retention->visitorCutoff($days)->toDateString();
        $query = ActivityVisitor::query()->whereDate('day', '<', $cutoff);

        if ($pretend) {
            return $query->count();
        }

        $daysWithRows = (clone $query)
            ->distinct()
            ->pluck('day')
            ->map($this->normalizeDay(...))
            ->values()
            ->all();

        $refusal = $this->upgrade->pruneRefusal('Activity visitors');

        throw_if($refusal !== null, RuntimeException::class, $refusal);

        // A day's markers go only once a rollup from the whole day has counted its site figure
        // too, so a day rolled up before that figure existed is counted again first.
        $counted = $this->retention->prunableDays($daysWithRows, [[
            ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE,
            ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY,
            ActivityVisitorsDailyMetricsCollector::WATERMARK_PREFIX,
        ]]);

        throw_if(array_diff($daysWithRows, $counted) !== [], RuntimeException::class, 'Activity visitors were not pruned because one or more expired days have not been rolled up since the day ended. Run capell:activity:rollup, which rolls up every held day still missing one.');

        ActivityMaintenanceLock::assertStillHeld();

        return $query->delete();
    }

    private function normalizeDay(mixed $day): string
    {
        return $day instanceof DateTimeInterface
            ? $day->format('Y-m-d')
            : substr((string) $day, 0, 10);
    }
}
