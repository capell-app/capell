<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardKpisAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Settings\AdminSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\Computed;
use Override;

/** Headline figures packages contribute (visitors, orders, conversion): the last 30 days against the 30 before. */
final class DashboardKpisFilamentWidget extends StatsOverviewWidget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardSkeleton;

    protected ?string $pollingInterval = null;

    protected static string $settingsKey = 'kpi_row';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static bool $isLazy = true;

    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        return self::canViewCheck();
    }

    /** @return list<DashboardKpiData> */
    #[Computed]
    public function kpis(): array
    {
        $actor = auth()->user();

        return $actor === null ? [] : BuildDashboardKpisAction::run($actor, null);
    }

    #[Override]
    protected function getPollingInterval(): ?string
    {
        $seconds = max(0, min(3600, AdminSettings::instance()->analytics_refresh_interval_seconds));

        return $seconds > 0 ? $seconds . 's' : null;
    }

    /** @return list<Stat> */
    #[Override]
    protected function getStats(): array
    {
        return array_map(static function (DashboardKpiData $kpi): Stat {
            $change = $kpi->changePercent();
            $description = $change === null
                ? __('capell-admin::dashboard.kpis.no_comparison', ['comparison' => $kpi->comparisonLabel])
                : ($change < 0
                    ? __('capell-admin::dashboard.kpis.down', ['percent' => abs($change), 'comparison' => $kpi->comparisonLabel])
                    : __('capell-admin::dashboard.kpis.up', ['percent' => abs($change), 'comparison' => $kpi->comparisonLabel]));
            $color = match ($kpi->trendTone()) {
                'good' => 'success',
                'bad' => 'danger',
                default => 'gray',
            };

            return Stat::make($kpi->label, $kpi->value)
                ->description((string) $description)
                ->color($color)
                ->chart($kpi->sparkline === [] ? null : $kpi->sparkline)
                ->url($kpi->url)
                ->extraAttributes(['data-kpi-card' => $kpi->key, 'data-trend' => $kpi->trendTone()]);
        }, $this->kpis());
    }

    #[Override]
    protected function getHeading(): ?string
    {
        return $this->getCachedStats() === [] ? null : (string) __('capell-admin::dashboard.kpis.heading');
    }

    #[Override]
    protected function getDescription(): ?string
    {
        return $this->getCachedStats() === [] ? null : (string) __('capell-admin::dashboard.kpis.caption');
    }
}
