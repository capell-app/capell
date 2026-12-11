<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Capell\Admin\Filament\Pages\CapellDashboard;
use Override;

/** A dashboard page built on the home dashboard that puts its own widget on everyone's dashboard, as the welcome tour does. */
final class PageDefaultsDashboard extends CapellDashboard
{
    protected static bool $shouldRegisterNavigation = false;

    #[Override]
    protected function pageDefaultWidgets(): array
    {
        return [SwitchableDashboardWidget::class];
    }
}
