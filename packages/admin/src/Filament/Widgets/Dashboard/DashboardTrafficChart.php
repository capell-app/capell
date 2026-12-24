<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardAnalyticsSnapshotAction;
use Capell\Admin\Actions\Dashboard\CanViewWorkFirstAnalyticsAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\Dashboard\DashboardAudienceWidget;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Support\Dates\DisplayDate;
use Carbon\CarbonImmutable;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Attributes\Locked;
use Override;

/**
 * @phpstan-type TrafficComparison array{current: list<int>, previous: list<int>, dates: list<string>, previousDates: list<string>, range: string, previousRange: string}
 */
class DashboardTrafficChart extends ChartWidget implements CapellFilamentWidgetContract, DashboardAudienceWidget
{
    use HasDashboardDateRange;
    use HasDashboardSkeleton;

    /** Set by the work-first dashboard, where the chart can take a full row and is kept to a readable height. */
    #[Locked]
    public bool $workFirstLayout = false;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    /** @var TrafficComparison|null */
    private ?array $comparison = null;

    #[Override]
    public static function settingsKey(): string
    {
        return 'traffic_comparison';
    }

    /** @return list<string> */
    #[Override]
    public static function rolesConfigKeys(): array
    {
        return [];
    }

    #[Override]
    public static function canView(): bool
    {
        $actor = auth()->user();

        return $actor !== null && static::authorisedSiteIds($actor, null) !== [];
    }

    /** Whether the person may read analytics for the selected site, or for any of their sites when none is selected. */
    public static function canViewSite(Authenticatable $actor, ?int $siteId): bool
    {
        return static::authorisedSiteIds($actor, $siteId) !== [];
    }

    #[Override]
    public static function hasRecordedVisits(Authenticatable $actor, string $period, ?int $siteId, ?string $language): bool
    {
        if (static::authorisedSiteIds($actor, $siteId) === []) {
            return false;
        }

        $end = CarbonImmutable::today('UTC');

        return array_sum(resolve(static::class)->dailyViews($actor, $end->subDays(self::days($period) * 2), $end, $siteId, $language)) > 0;
    }

    /** The name on the card, which the Edit dashboard list reuses so the two never drift apart. */
    public static function cardHeading(): string
    {
        return (string) __('capell-admin::dashboard.traffic_comparison');
    }

    #[Override]
    public function getHeading(): string
    {
        return static::cardHeading();
    }

    #[Override]
    public function getDescription(): ?string
    {
        $comparison = $this->comparison();
        $current = array_sum($comparison['current']);
        $previous = array_sum($comparison['previous']);
        if ($current === 0 && $previous === 0) {
            return (string) __('capell-admin::dashboard.traffic_no_visits');
        }

        if ($previous === 0) {
            return (string) __('capell-admin::dashboard.traffic_no_history', ['views' => number_format($current), 'range' => $comparison['previousRange']]);
        }

        $difference = $current - $previous;

        $parameters = ['views' => number_format($current), 'difference' => number_format(abs($difference)), 'percent' => abs((int) round($difference / $previous * 100))];

        return (string) ($difference < 0
            ? __('capell-admin::dashboard.traffic_down', $parameters)
            : __('capell-admin::dashboard.traffic_up', $parameters));
    }

    protected static function allowed(Authenticatable $actor, ?int $siteId = null): bool
    {
        return resolve(CanViewWorkFirstAnalyticsAction::class)->handle($actor, $siteId);
    }

    /** @return list<int> */
    protected static function authorisedSiteIds(Authenticatable $actor, ?int $siteId): array
    {
        $evaluator = resolve(DashboardSiteEvaluator::class);

        return array_values(array_filter($evaluator->siteIds($actor, $siteId), fn (int $candidate): bool => $evaluator->allows($actor, $candidate, fn (): bool => static::allowed($actor, $candidate))));
    }

    protected static function days(string $period): int
    {
        return match ($period) {
            'today' => 1, 'this_week' => 7, 'this_year' => 365, default => 30
        };
    }

    protected function rejectInvalidWorkFirstScope(): bool
    {
        return true;
    }

    #[Override]
    protected function getMaxHeight(): ?string
    {
        return $this->workFirstLayout ? '18rem' : parent::getMaxHeight();
    }

    #[Override]
    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getData(): array
    {
        $comparison = $this->comparison();

        return ['labels' => array_map(static fn (string $day): string => CarbonImmutable::parse($day)->format('j M'), $comparison['dates']), 'datasets' => [
            ['label' => __('capell-admin::dashboard.traffic_current', ['range' => $comparison['range']]), 'data' => $comparison['current'], 'comparisonDates' => $comparison['dates'], 'comparisonLabel' => __('capell-admin::dashboard.traffic_current', ['range' => '']), 'borderColor' => '#2563eb', 'backgroundColor' => 'transparent', 'pointRadius' => 0],
            ['label' => __('capell-admin::dashboard.traffic_previous', ['range' => $comparison['previousRange']]), 'data' => $comparison['previous'], 'comparisonDates' => $comparison['previousDates'], 'comparisonLabel' => __('capell-admin::dashboard.traffic_previous', ['range' => '']), 'borderColor' => '#64748b', 'backgroundColor' => 'transparent', 'borderDash' => [6, 4], 'pointRadius' => 0],
        ]];
    }

    #[Override]
    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
        {
            scales: {
                y: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } },
                x: { ticks: { maxRotation: 0, minRotation: 0, maxTicksLimit: 6 } }
            },
            interaction: { mode: 'index', intersect: false },
            plugins: { tooltip: { callbacks: {
                title: (items) => {
                    const index = items[0]?.dataIndex ?? 0;
                    return (items[0]?.chart.data.datasets ?? []).map(dataset =>
                        dataset.comparisonLabel + dataset.comparisonDates[index] + ' UTC'
                    );
                }
            } } }
        }
        JS);
    }

    /** @return array<string, int> */
    protected function dailyViews(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): array
    {
        return resolve(BuildDashboardAnalyticsSnapshotAction::class)->dailyViews($actor, $start, $end, $siteId, $language);
    }

    /** @return TrafficComparison */
    private function comparison(): array
    {
        if ($this->comparison !== null) {
            return $this->comparison;
        }

        $days = self::days($this->getDashboardPeriod());
        $end = CarbonImmutable::today('UTC');
        $start = $end->subDays($days);
        $previousStart = $start->subDays($days);
        $actor = auth()->user();
        $byDay = $actor !== null && static::authorisedSiteIds($actor, $this->getDashboardSiteId()) !== [] ? $this->dailyViews($actor, $previousStart, $end, $this->getDashboardSiteId(), $this->getDashboardLanguage()) : [];
        $current = [];
        $previous = [];
        $dates = [];
        $previousDates = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $day = $start->addDays($offset)->toDateString();
            $previousDay = $previousStart->addDays($offset)->toDateString();
            $current[] = $byDay[$day] ?? 0;
            $previous[] = $byDay[$previousDay] ?? 0;
            $dates[] = $day;
            $previousDates[] = $previousDay;
        }

        return $this->comparison = ['current' => $current, 'previous' => $previous, 'dates' => $dates, 'previousDates' => $previousDates, 'range' => DisplayDate::date($start) . ' – ' . DisplayDate::date($end->subDay()), 'previousRange' => DisplayDate::date($previousStart) . ' – ' . DisplayDate::date($start->subDay())];
    }
}
