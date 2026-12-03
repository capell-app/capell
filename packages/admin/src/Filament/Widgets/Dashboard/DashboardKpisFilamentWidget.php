<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardKpisAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Override;

/** Headline figures packages contribute (visitors, orders, conversion): the last 30 days against the 30 before. */
final class DashboardKpisFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;

    protected static string $settingsKey = 'kpi_row';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static bool $isLazy = true;

    protected string $view = 'capell-admin::widgets.dashboard.kpi-row';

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

        return $actor === null ? [] : BuildDashboardKpisAction::run($actor, $this->getDashboardSiteId());
    }

    #[Override]
    public function placeholder(): View
    {
        return view('capell-admin::widgets.dashboard.status-strip-placeholder', ['count' => 3]);
    }
}
