<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Filament\Widgets\Widget;

/** A dashboard widget with a positive sort, so its saved order applies (a widget without one is pinned first). */
final class MarketingSectionWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** @var array<int, string> */
    protected static array $rolesConfigKeys = ['super_admin'];

    protected static string $settingsKey = 'widget_marketing_section';

    protected static ?int $sort = 10;

    /** @var view-string */
    protected string $view = 'capell-admin::widgets.stub';

    public static function dashboardSection(): DashboardWidgetSectionEnum
    {
        return DashboardWidgetSectionEnum::Marketing;
    }
}
