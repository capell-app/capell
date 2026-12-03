<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardAlertsAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Override;

/**
 * The status strip at the top of the dashboard: one small card per area (health, updates and security,
 * content, and whatever packages add), each green when fine and amber or red when someone is needed.
 */
final class DashboardAlertsFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;

    protected static string $settingsKey = 'status_strip';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static bool $isLazy = true;

    protected string $view = 'capell-admin::widgets.dashboard.status-strip';

    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        return self::canViewCheck();
    }

    /** @return list<DashboardAlertData> */
    #[Computed]
    public function cards(): array
    {
        $actor = auth()->user();

        return $actor === null ? [] : BuildDashboardAlertsAction::run($actor, $this->getDashboardSiteId());
    }

    #[Override]
    public function placeholder(): View
    {
        return view('capell-admin::widgets.dashboard.status-strip-placeholder', ['count' => 4]);
    }
}
