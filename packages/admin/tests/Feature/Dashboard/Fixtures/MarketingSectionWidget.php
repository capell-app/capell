<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Filament\Widgets\Widget;

/** A dashboard widget on Filament's default sort, which follows its saved order and section. */
final class MarketingSectionWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** @var array<int, string> */
    protected static array $rolesConfigKeys = ['super_admin'];

    protected static string $settingsKey = 'widget_marketing_section';

    /** @var view-string */
    protected string $view = 'capell-admin::widgets.stub';

    public static function dashboardSection(): DashboardWidgetSectionEnum
    {
        return DashboardWidgetSectionEnum::Marketing;
    }
}
