<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Filament\Panel;
use Filament\PanelProvider;
use Override;

/** The admin panel as an installation writes it into the application, with Capell as a plugin of it. */
final class OwnAdminPanelProvider extends PanelProvider
{
    #[Override]
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->plugin(CapellAdminPlugin::make());
    }
}
