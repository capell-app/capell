<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardAlertsAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Dashboard\Alerts\HealthDashboardAlertContributor;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\Computed;
use Override;

/**
 * The status strip at the top of the dashboard: one small card per area (health, updates and security,
 * content, and whatever packages add), each green when fine and amber or red when someone is needed.
 */
final class DashboardAlertsFilamentWidget extends StatsOverviewWidget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardSkeleton;

    protected static string $settingsKey = 'status_strip';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static bool $isLazy = true;

    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        return self::canViewCheck();
    }

    /** The health checks start other programs and take seconds, so a dashboard without a kept result fetches this strip by itself. */
    public static function loadsAlone(): bool
    {
        return self::canView() && ! resolve(HealthDashboardAlertContributor::class)->hasKeptChecks(auth()->user());
    }

    /** @return list<DashboardAlertData> */
    #[Computed]
    public function cards(): array
    {
        $actor = auth()->user();

        return $actor === null ? [] : BuildDashboardAlertsAction::run($actor, null);
    }

    #[Override]
    protected function getPollingInterval(): ?string
    {
        $seconds = max(0, min(3600, AdminSettings::instance()->cache_health_refresh_interval_seconds));

        return $seconds > 0 ? $seconds . 's' : null;
    }

    /** @return list<Stat> */
    #[Override]
    protected function getStats(): array
    {
        return array_map(static function (DashboardAlertData $card): Stat {
            $state = $card->state();
            $color = match ($state->value) {
                'critical' => 'danger',
                'attention' => 'warning',
                'healthy' => 'success',
                default => 'gray',
            };

            return Stat::make($card->title, $card->value())
                ->description($card->explanation())
                ->color($color)
                ->url($card->url)
                ->extraAttributes(['data-status-card' => $card->key, 'data-state' => $state->value]);
        }, $this->cards());
    }

    #[Override]
    protected function getHeading(): string
    {
        return (string) __('capell-admin::dashboard.alerts.heading');
    }
}
