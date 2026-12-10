<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildDashboardAttentionAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Override;

final class NeedsAttentionFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;

    protected static string $settingsKey = 'needs_attention';

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['author', 'editor', 'administrator', 'super_admin'];

    protected string $view = 'capell-admin::widgets.dashboard.needs-attention';

    protected int|string|array $columnSpan = 'full';

    /** Renders with the page so the dashboard never shows an empty placeholder card while it loads. */
    protected static bool $isLazy = false;

    #[Override]
    public static function canView(): bool
    {
        return self::canViewCheck() && PageResource::canViewAny();
    }

    /** @return list<ReportFindingData> */
    public function findings(): array
    {
        $actor = auth()->user();

        return $actor === null ? [] : BuildDashboardAttentionAction::run($actor, $this->getDashboardSiteId());
    }

    /** When the findings behind this tile were last refreshed, or null while they have not been. */
    public function refreshedAt(): ?CarbonImmutable
    {
        $actor = auth()->user();

        return $actor === null ? null : BuildDashboardAttentionAction::make()->refreshedAt($actor, $this->getDashboardSiteId());
    }
}
