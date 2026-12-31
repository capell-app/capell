<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Override;

/** A host application's own panel, with its own brand, dashboard and resource, that adds Capell. */
final class HostPanelProvider extends PanelProvider
{
    public const string BRAND = 'Acme Back Office';

    public const string GROUP = 'Website content';

    /** Whether the host adds Capell embedded, or as today's standalone plugin. */
    public static bool $embedded = true;

    public static string $id = 'backoffice';

    /** Whether the host asks before unsaved changes are left, on its own account. */
    public static bool $unsavedChangesAlerts = false;

    #[Override]
    public function panel(Panel $panel): Panel
    {
        $plugin = CapellAdminPlugin::make();

        return $panel
            ->default()
            ->id(self::$id)
            ->path('backoffice')
            ->login()
            ->unsavedChangesAlerts(self::$unsavedChangesAlerts)
            ->brandName(self::BRAND)
            ->pages([HostDashboard::class])
            ->resources([HostUserResource::class])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class])
            ->plugin(self::$embedded ? $plugin->embedded(self::GROUP) : $plugin);
    }
}
