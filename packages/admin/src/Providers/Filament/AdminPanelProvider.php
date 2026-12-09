<?php

declare(strict_types=1);

namespace Capell\Admin\Providers\Filament;

use Capell\Admin\Enums\FilamentColorEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Http\Middleware\AddAdminSecurityHeaders;
use Capell\Admin\Http\Middleware\ProfileAdminRequest;
use Capell\Admin\Http\Middleware\SetSitePermissionScope;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminRuntimeActivator;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\Widget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Override;
use Pboivin\FilamentPeek\FilamentPeekPlugin;
use Pboivin\FilamentPeek\FilamentPeekServiceProvider as BaseFilamentPeekServiceProvider;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    #[Override]
    public function panel(Panel $panel): Panel
    {
        $foundationMiddlewareNamespace = implode('\\', ['Illuminate', 'Foundation', 'Http', 'Middleware']);
        $preventRequestForgeryMiddleware = $foundationMiddlewareNamespace . '\\PreventRequestForgery';
        $requestForgeryMiddleware = class_exists($preventRequestForgeryMiddleware)
            ? $preventRequestForgeryMiddleware
            : $foundationMiddlewareNamespace . '\\VerifyCsrfToken';

        $this->app->make(AdminRuntimeActivator::class)->prepare();

        if (! $this->app->providerIsLoaded(BaseFilamentPeekServiceProvider::class)) {
            $this->app->register(BaseFilamentPeekServiceProvider::class);
        }

        /** @var list<class-string<Widget>> $widgets */
        $widgets = [
            ...CapellAdmin::getWidgets(),
            FilamentInfoWidget::class,
        ];

        return $panel
            ->default()
            ->id(AdminPanelEntrypoint::PANEL)
            ->domain(AdminPanelEntrypoint::domain())
            ->path(AdminPanelEntrypoint::path())
            ->login()
            ->unsavedChangesAlerts()
            // The notification bell, for package alerts (a new mail source, Notes mentions and reminders). It reads the
            // notifications table, so an app without one keeps a working panel with no bell.
            ->databaseNotifications(static fn (): bool => self::hasNotificationsTable())
            ->databaseNotificationsPolling('60s')
            ->strictAuthorization()
            ->colors(FilamentColorEnum::colors())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                CapellAdmin::getDashboardPage(),
            ])
            ->passwordReset()
            ->viteTheme('resources/css/filament/admin/theme.css', 'build/filament')
            ->navigationItems(CapellAdmin::getNavigationItems())
            ->navigationGroups(CapellAdmin::getNavigationGroups())
            ->bootUsing(function (): void {
                $this->app->make(AdminRuntimeActivator::class)->activate();
            })
            ->sidebarFullyCollapsibleOnDesktop()
            ->widgets($widgets)
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                $requestForgeryMiddleware,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                AddAdminSecurityHeaders::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                SetSitePermissionScope::class,
            ], isPersistent: true)
            ->authMiddleware([
                ProfileAdminRequest::class,
            ])
            ->plugin(CapellAdminPlugin::make()
                ->discoverConfigurators(in: app_path('Filament/Configurators'), for: 'App\\Filament\\Configurators'))
            ->plugin(FilamentPeekPlugin::make());
    }

    private static function hasNotificationsTable(): bool
    {
        return once(static function (): bool {
            try {
                return Schema::hasTable('notifications');
            } catch (Throwable) {
                return false;
            }
        });
    }
}
