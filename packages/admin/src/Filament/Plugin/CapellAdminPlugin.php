<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Plugin;

use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\AdminWorkspaceItemData;
use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Enums\AdminWorkspaceEnum;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\TransferDownloadEnum;
use Capell\Admin\Exceptions\PanelTopologyRefreshRequiredException;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\AvatarProviders\InlineSvgAvatarProvider;
use Capell\Admin\Filament\Concerns\KeepsTypedWork;
use Capell\Admin\Filament\GlobalSearch\CapellGlobalSearchProvider;
use Capell\Admin\Filament\Pages\AbstractPackageSettingsPage;
use Capell\Admin\Filament\Pages\Auth\AcceptInvitation;
use Capell\Admin\Filament\Pages\Auth\ChangeTemporaryPassword;
use Capell\Admin\Filament\Pages\Auth\ConfirmAddress;
use Capell\Admin\Filament\Pages\Auth\RequestLoginLink;
use Capell\Admin\Filament\Pages\Auth\SignInWithLink;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Http\Controllers\RedirectToDeletedPagesController;
use Capell\Admin\Http\Controllers\SignedInAgainController;
use Capell\Admin\Http\Controllers\UndoDeleteController;
use Capell\Admin\Http\Middleware\ApplyAdminHeaderSettings;
use Capell\Admin\Http\Middleware\EnforceLockdownAdminAccess;
use Capell\Admin\Http\Middleware\ProfileAdminRequest;
use Capell\Admin\Http\Middleware\RequireSamePersonAsPage;
use Capell\Admin\Http\Middleware\RequireTemporaryPasswordChange;
use Capell\Admin\Http\Middleware\RunOnCapellScreens;
use Capell\Admin\Http\Middleware\SetAdminLocale;
use Capell\Admin\Http\Middleware\ShowInstallCommandWhenCapellIsNotInstalled;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Install\AdminInstallState;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\Loader\SiteLoader;
use Capell\Admin\Support\Navigation\EmbeddedNavigationManager;
use Capell\Admin\Support\Navigation\WorkspaceNavigationManager;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Admin\Support\Pages\EditRecordAfterHeading;
use Capell\Admin\Support\Panels\LatePanels;
use Capell\Admin\Support\Schemas\SectionNesting;
use Capell\Admin\Support\SitePermissionScopeResolver;
use Capell\Core\Actions\Packages\FindUnmetPackageRequirementsAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Closure;
use Filament\Actions\Action;
use Filament\Clusters\Cluster;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament as FilamentFacade;
use Filament\FilamentManager;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Navigation\NavigationManager;
use Filament\Notifications\Notification;
use Filament\Pages\BasePage;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page as FilamentPage;
use Filament\Pages\SettingsPage as FilamentSettingsPage;
use Filament\Panel;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View;
use LaraZeus\SpatieTranslatable\SpatieTranslatablePlugin;
use Livewire\Component;
use Livewire\Livewire;
use LogicException;
use Override;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use TypeError;
use UnitEnum;

class CapellAdminPlugin implements Plugin
{
    public const string ID = 'capell-admin';

    /** Container marker: the host's navigation manager is wrapped once per application. */
    private const string EMBEDDED_NAVIGATION_MARKER = 'capell-admin.embedded-navigation';

    /** Container key: takes back the date format given to detail views in a host's panel, so that it is there once. */
    private const string FORGET_EMBEDDED_SCHEMA_DATES = 'capell-admin.forget-embedded-schema-dates';

    protected bool $embedded = false;

    protected string|UnitEnum|null $embeddedNavigationGroup = null;

    public static function make(): static
    {
        return resolve(static::class);
    }

    public static function get(): FilamentManager|Plugin
    {
        return filament(resolve(static::class)->getId());
    }

    /**
     * The authenticated-request middleware Capell adds to the admin panel.
     *
     * Standalone routes that live under the panel path, such as the Marketplace
     * callbacks, must carry the same stack: the installed panel runtime only
     * treats a panel-associated route as fully covered (and only propagates
     * later security middleware to it) when every one of these is present.
     *
     * @return list<class-string>
     */
    public static function authMiddleware(): array
    {
        return [
            ShowInstallCommandWhenCapellIsNotInstalled::class,
            EnforceLockdownAdminAccess::class,
            SetAdminLocale::class,
            ProfileAdminRequest::class,
        ];
    }

    #[Override]
    public function getId(): string
    {
        return static::ID;
    }

    /**
     * Add Capell's screens to a panel the host already runs, leaving the panel's brand, sign-in,
     * dashboard, navigation layout, theme and other screens as the host set them. Capell's screens
     * are listed under one navigation group, and access comes from Capell's own role store, so the
     * install must run in embedded mode (`CAPELL_PANEL_MODE=embedded`). The group may be the host's
     * own navigation group enum.
     */
    public function embedded(string|UnitEnum|null $navigationGroup = null): static
    {
        $this->embedded = true;
        $this->embeddedNavigationGroup = $navigationGroup;

        return $this;
    }

    public function isEmbedded(): bool
    {
        return $this->embedded;
    }

    public function getEmbeddedNavigationGroup(): string|UnitEnum
    {
        if ($this->embeddedNavigationGroup instanceof UnitEnum) {
            return $this->embeddedNavigationGroup;
        }

        if (is_string($this->embeddedNavigationGroup) && trim($this->embeddedNavigationGroup) !== '') {
            return $this->embeddedNavigationGroup;
        }

        $configured = config('capell-admin.embedded.navigation_group');

        return is_string($configured) && trim($configured) !== ''
            ? $configured
            : (string) __('capell-admin::navigation.group_embedded');
    }

    #[Override]
    public function boot(Panel $panel): void
    {
        if ($this->embedded) {
            $this->bootEmbedded();

            return;
        }

        $this->registerNavigationGroups($panel);
        app()->scoped(NavigationManager::class, WorkspaceNavigationManager::class);

        Table::configureUsing(function (Table $table): void {
            $this->applyDefaultSort($table);
            $this->applyDateFormats($table);
        });
        Schema::configureUsing(function (Schema $schema): void {
            $this->applyDateFormats($schema);
        });

        $this->configureCreateActions();
        $this->configureFormSections();
        $this->keepSaveInView();
    }

    public function discoverConfigurators(string $in, string $for): static
    {
        return $this;
    }

    #[Override]
    public function register(Panel $panel): void
    {
        $this->askBeforeUnsavedChangesAreLost($panel);

        // Installed packages start next, and some register admin routes at once.
        if ($this->embedded) {
            AdminPanelEntrypoint::embedIn($panel);
        }

        if (! resolve(LatePanels::class)->applicationHasStarted()) {
            resolve(InstalledRuntimeLifecycle::class)->refreshForBootstrap();
        }

        if ($this->embedded) {
            $this->registerEmbedded($panel);

            return;
        }

        /** @var view-string $logoView */
        $logoView = 'capell-admin::img.logo';
        /** @var view-string $sitesView */
        $sitesView = 'capell-admin::components.header.sites';
        /** @var view-string $languageSelectView */
        $languageSelectView = 'capell-admin::components.user-menu.admin-language-select';
        /** @var view-string $lockdownBannerView */
        $lockdownBannerView = 'capell-admin::components.header.lockdown-banner';
        /** @var view-string $headerActionsView */
        $headerActionsView = 'capell-admin::components.header.actions';
        /** @var view-string $paletteToolsView */
        $paletteToolsView = 'capell-admin::components.palette-tools';
        /** @var view-string $hiddenNavigationInitialStateView */
        $hiddenNavigationInitialStateView = 'capell-admin::components.hidden-navigation-initial-state';
        /** @var view-string $ownGroupsInitialStateView */
        $ownGroupsInitialStateView = 'capell-admin::components.own-groups-initial-state';

        // A panel made by filament:install signs people in but offers no way back in after a forgotten password.
        if ($panel->hasLogin() && ! $panel->hasPasswordReset()) {
            $panel->passwordReset();
        }

        // Nor does it show the bell, where a page sent for review, Notes mentions and package alerts arrive.
        $this->addNotificationBell($panel, static fn (): bool => true);

        $panel->authMiddleware(self::authMiddleware());
        // Persistent, so Livewire update requests from a page rendered earlier are held back too.
        $panel->authMiddleware([RequireTemporaryPasswordChange::class], isPersistent: true);
        // What was opened by one person is never saved in the name of another.
        $panel->authMiddleware([RequireSamePersonAsPage::class], isPersistent: true);
        // One search box finds records, settings and actions. A panel given its own provider keeps it.
        // The configured values are read as set, so a position left to Filament's default stays lazy.
        [$searchProvider, $searchPosition] = (fn (): array => [$this->globalSearchProvider, $this->globalSearchPosition])->call($panel);
        if (in_array($searchProvider, [true, DefaultGlobalSearchProvider::class], true)) {
            $panel->globalSearch(CapellGlobalSearchProvider::class, $searchPosition);
        }

        // The search box is panel configuration, so its site-wide switch is applied per request.
        $panel->authMiddleware([ApplyAdminHeaderSettings::class], isPersistent: true);
        // Filament's global export and import downloads are served through the panel they were started in.
        $panel->authenticatedRoutes(TransferDownloadEnum::registerPanelRoutes(...));
        // Invited people choose their password here before they have an account session.
        $panel->routes(AcceptInvitation::registerInvitationRoute(...));
        // One-time sign-in links: asking for one by email, and the page each link opens.
        $panel->routes(RequestLoginLink::registerRoute(...));
        $panel->routes(SignInWithLink::registerRoute(...));
        // Where a link that confirms an email address lands. The person may be signed out, or on another device.
        $panel->routes(ConfirmAddress::registerRoute(...));
        // A bookmark to the old page of deleted records opens the deleted pages.
        $panel->authenticatedRoutes(RedirectToDeletedPagesController::registerRoute(...));
        // The Undo button under the message after a delete.
        $panel->authenticatedRoutes(UndoDeleteController::registerRoute(...));
        // Someone who signed in with a temporary password chooses their own here before anything else.
        $panel->authenticatedRoutes(ChangeTemporaryPassword::registerRoute(...));
        $panel->renderHook(
            name: PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
            hook: function (): ?View {
                $url = RequestLoginLink::url();

                return $url === null ? null : view('capell-admin::components.auth.login-link', ['url' => $url]);
            },
        );
        // The install chose a password nobody saw, so a developer needs the way back in. Never on a site others can reach.
        $panel->renderHook(
            name: PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
            hook: fn (): ?View => app()->isLocal() && AdminLoginLinks::enabled() ? view('capell-admin::components.auth.local-sign-in-hint') : null,
        );

        $panel->renderHook(
            name: PanelsRenderHook::STYLES_BEFORE,
            hook: fn (): string => $this->stylesheets(AdminServiceProvider::CSS_LAYER_ORDER_ASSET_ID, AdminServiceProvider::CSS_ADMIN_ASSET_ID, AdminServiceProvider::CSS_PANEL_ASSET_ID),
        );

        if (! CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled()) {
            $pages = CapellAdmin::getAdminSurfaceRegistry()->pages();

            $panel->pages($pages);

            return;
        }

        $this->registerInstalledPackageAdminProviders()
            ->registerConfigurators()
            ->registerPlugins($panel)
            ->synchronizeAdminSurface($panel)
            ->registerBuiltInWorkspaces()
            ->registerNavigationItems($panel)
            ->registerSettings($panel);

        resolve(LatePanels::class)->whenStarted(function () use ($panel): void {
            try {
                $this->synchronizePanelAdminSurface($panel);
            } catch (Throwable $throwable) {
                // The panel guard recorded the cause; bootstrap must still serve public routes.
                throw_unless(resolve(InstalledPanelRuntime::class)->isUnavailable($panel->getId()), $throwable);
            }
        });

        $panel->renderHook(
            name: PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
            hook: EditRecordAfterHeading::render(...),
        );

        $this->autosavePageEditor($panel);
        $this->keepTypedWork($panel);
        $this->loadFormScript($panel);

        $panel->renderHook(
            name: PanelsRenderHook::BODY_END,
            hook: fn (): ?View => FilamentFacade::auth()->check()
                ? view('capell-admin::components.agent-bridge')
                : null,
        );

        $panel
            ->brandName('Capell')
            ->brandLogo(fn (): View => view($logoView))
            ->brandLogoHeight('2.2rem')
            // List screens are the top of their section, so a trail back to themselves adds nothing.
            ->breadcrumbs(static fn (): bool => ! (Livewire::current() instanceof ListRecords))
            ->defaultAvatarProvider(InlineSvgAvatarProvider::class)
            ->userMenuItems($this->getUserMenuItems())
            // The header holds the site preview or switcher, the search box, then Tools, before the user menu.
            // Each item can be switched off site-wide in the admin settings; the user menu always stays.
            ->renderHook(
                name: PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                hook: fn (): ?View => CapellAdmin::settings()->showsHeaderItem(AdminHeaderItemEnum::SitePreview->value)
                    ? view($sitesView, ['sites' => SiteLoader::getSites(toChooseFrom: true)])
                    : null,
            )
            ->renderHook(
                name: PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                hook: fn (): View => view($headerActionsView),
            )
            ->renderHook(
                name: PanelsRenderHook::USER_MENU_PROFILE_AFTER,
                hook: fn (): View => view($languageSelectView),
            )
            ->renderHook(
                name: PanelsRenderHook::HEAD_START,
                hook: fn (): ?View => CapellAdmin::settings()->sidebar_collapsible->hidesNavigationUntilOpened()
                    ? view($hiddenNavigationInitialStateView)
                    : null,
            )
            ->renderHook(
                name: PanelsRenderHook::SIDEBAR_NAV_END,
                hook: fn (): View => view($ownGroupsInitialStateView),
            )
            ->renderHook(
                name: PanelsRenderHook::BODY_START,
                hook: fn (): ?View => FilamentFacade::getCurrentPanel() !== null && FilamentFacade::auth()->check() && resolve(AdminInstallState::class)->installed()
                    ? view($paletteToolsView)
                    : null,
            )
            ->renderHook(
                name: PanelsRenderHook::BODY_START,
                hook: fn (): View => view($lockdownBannerView),
            );
    }

    /** What installed packages add to the application itself, which a command needs before it needs a panel. */
    public function registerPackages(): void
    {
        resolve(InstalledRuntimeLifecycle::class)->refreshForBootstrap();
        $this->registerInstalledPackageAdminProviders()->registerConfigurators();
    }

    public function synchronizeCurrentPanelAdminSurface(): void
    {
        $panel = FilamentFacade::getCurrentPanel();

        if (! $panel instanceof Panel) {
            return;
        }

        $this->synchronizePanelAdminSurface($panel);
    }

    public function synchronizePanelAdminSurface(Panel $panel): void
    {
        // Callers resolve a fresh plugin; the one the panel holds knows whether it is embedded.
        $registered = $this->registeredOn($panel);
        if ($registered !== $this) {
            $registered->synchronizePanelAdminSurface($panel);

            return;
        }

        $runtime = resolve(InstalledPanelRuntime::class);
        if (new ReflectionProperty($panel, 'id')->isInitialized($panel) && $runtime->isUnavailable($panel->getId())) {
            // Lifecycle callers may finish unrelated work without replaying denied wiring.
            $message = __('capell-admin::message.extension_panel_refresh_deferred', ['panel' => $panel->getId()]);
            Log::warning($message, ['panel' => $panel->getId()]);
            Notification::make('extension-panel-refresh-deferred-' . $panel->getId())
                ->title($message)
                ->body(__('capell-core::runtime-refresh.application_unavailable'))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        $runtime->guard($panel, function () use ($panel): void {
            $this->registerInstalledPackageAdminProviders()->registerConfigurators();
            // Route topology and Livewire component membership belong to bootstrap.
            if (! resolve(LatePanels::class)->applicationHasStarted()) {
                $this->synchronizeAdminSurface($panel);
            }

            resolve(InstalledPanelRuntime::class)->extend($panel);
            if (new ReflectionProperty($panel, 'id')->isInitialized($panel)) {
                $panel->register();
            }

            app()->forgetInstance(NavigationManager::class);
        });
    }

    protected function registerPages(Panel $panel): self
    {
        // Discovery contributes into the registry and returns its complete page list.
        $pages = $this->discoverInstalledPackageFilamentPages();

        if ($this->embedded) {
            // The host keeps its own dashboard: Capell's dashboard pages stay out of its panel.
            $pages = array_values(array_filter(
                $pages,
                static fn (string $page): bool => ! is_a($page, CapellDashboard::class, true),
            ));
            // Capell's Users and Roles screens stay out too, so its own roles are given here.
            $pages[] = PeoplePage::class;
        }

        $panel->pages(array_values(array_diff($pages, $panel->getPages())));

        return $this;
    }

    protected function synchronizeAdminSurface(Panel $panel): self
    {
        return $this
            ->registerPages($panel)
            ->registerResources($panel)
            ->registerWidgets($panel);
    }

    protected function registerBuiltInWorkspaces(): self
    {
        // Editor remains tied to the configured editor role. Marketer and
        // Operator are workspace lenses, not provisioned authentication roles,
        // so their built-ins are permission-only and remain host-configurable
        // through the registered permission contract.
        CapellAdmin::registerWorkspace(new AdminWorkspaceItemData(
            key: 'capell.pages',
            label: static fn (Authenticatable $actor): string => PageResource::getNavigationLabel(),
            url: static fn (Authenticatable $actor): string => PageResource::getUrl('index', isAbsolute: false),
            workspaces: [AdminWorkspaceEnum::Editor],
            roles: [$this->workspaceRole('editor')],
            permission: ResourceEnum::Page->permission('view_any'),
            description: static fn (Authenticatable $actor): string => (string) __('capell-admin::workspace.tool_descriptions.pages'),
            icon: Heroicon::OutlinedDocumentText,
            sort: 10,
        ));

        CapellAdmin::registerWorkspace(new AdminWorkspaceItemData(
            key: 'capell.site-health',
            label: static fn (Authenticatable $actor): string => SiteHealthPage::getNavigationLabel(),
            url: static fn (Authenticatable $actor): string => SiteHealthPage::getUrl(isAbsolute: false),
            workspaces: [AdminWorkspaceEnum::Operator],
            roles: [],
            permission: 'View:' . class_basename(SiteHealthPage::class),
            description: static fn (Authenticatable $actor): string => (string) __('capell-admin::generic.site_health_info'),
            icon: Heroicon::OutlinedHeart,
            sort: 30,
        ));

        return $this;
    }

    protected function registerPlugins(Panel $panel): self
    {
        // An embedded install keeps the host's roles to itself: no Roles screen and no Shield plugin.
        $embedded = InstallMode::isEmbedded();

        if (! $embedded) {
            $panel->resources([
                RoleResource::class,
            ]);
        }

        if (! $embedded && ! $panel->hasPlugin('filament-shield')) {
            $panel->plugin(
                FilamentShieldPlugin::make()
                    ->navigationGroup(NavigationGroupEnum::Users)
                    ->navigationIcon(Heroicon::OutlinedKey)
                    ->activeNavigationIcon(Heroicon::Key)
                    ->navigationSort(4)
                    ->globallySearchable(false),
            );
        }

        if (! $panel->hasPlugin('spatie-laravel-translatable')) {
            $panel->plugin(SpatieTranslatablePlugin::make());
        }

        try {
            resolve(InstalledPanelRuntime::class)->extend($panel);
        } catch (PanelTopologyRefreshRequiredException) {
            // Cold installs can construct a panel after application boot, outside the
            // runtime-refresh listener. Keep it withheld without aborting the install.
            $id = new ReflectionProperty($panel, 'id')->isInitialized($panel) ? $panel->getId() : 'admin';
            Log::warning(__('capell-admin::message.extension_panel_refresh_deferred', ['panel' => $id]), ['panel' => $id]);
        }

        return $this;
    }

    /** The screen a detail view is on, or null while it has none. Filament has no way to ask whether it has one. */
    private static function screenOf(Schema $schema): ?object
    {
        try {
            return $schema->getLivewire();
        } catch (TypeError) {
            return null;
        }
    }

    /** Links to Admin's published stylesheets. They load before the panel's theme, whose rules outside a CSS layer can override them. */
    private function stylesheets(string ...$ids): string
    {
        $links = [];

        foreach (FilamentAsset::getStyles([AdminServiceProvider::$packageName]) as $style) {
            if ($style instanceof Css && in_array($style->getId(), $ids, true)) {
                $links[] = $style->getHtml()->toHtml();
            }
        }

        return implode("\n", $links);
    }

    /**
     * An application whose notifications the bell cannot read keeps a working panel without it.
     * The configured value is read as set, so nothing asks the database while the panel is being built.
     *
     * @param  Closure(): bool  $isWanted
     */
    private function addNotificationBell(Panel $panel, Closure $isWanted): void
    {
        if ((fn (): bool|Closure => $this->hasDatabaseNotifications)->call($panel) === false) {
            $panel->databaseNotifications(static fn (): bool => $isWanted() && NotificationBell::worksFor($panel->auth()->user()))
                ->databaseNotificationsPolling('60s');
        }
    }

    private function registerEmbedded(Panel $panel): void
    {
        throw_unless(InstallMode::isEmbedded(), LogicException::class, sprintf(
            "CapellAdminPlugin::make()->embedded() needs %s=embedded (capell.install.mode), so Capell keeps its roles in its own table and leaves the host's permission tables alone.",
            'CAPELL_PANEL_MODE',
        ));

        resolve(AdminRuntimeActivator::class)->prepare();

        // Site scope, lockdown, locale and profiling, on Capell's own screens only. Persistent, so a
        // lockdown also stops Livewire updates from a Capell screen rendered before it began.
        $panel->authMiddleware([RunOnCapellScreens::class], isPersistent: true);
        $panel->authenticatedRoutes(TransferDownloadEnum::registerPanelRoutes(...));

        if (! CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled()) {
            // Nothing to add until `capell:install` has run; the host's panel serves as before.
            return;
        }

        $this->registerInstalledPackageAdminProviders()
            ->registerConfigurators()
            ->registerPlugins($panel)
            ->synchronizeAdminSurface($panel);

        // Pages sent for review, Notes mentions and package alerts arrive in the bell. A panel that has one keeps it;
        // otherwise the people who use Capell get it, and nobody else in the application sees anything new.
        $this->addNotificationBell($panel, static fn (): bool => CapellScreen::isFor($panel->auth()->user()));

        resolve(LatePanels::class)->whenStarted(function () use ($panel): void {
            try {
                $this->synchronizePanelAdminSurface($panel);
            } catch (Throwable $throwable) {
                // The panel guard recorded the cause; bootstrap must still serve public routes.
                throw_unless(resolve(InstalledPanelRuntime::class)->isUnavailable($panel->getId()), $throwable);
            }
        });

        /** @var view-string $sitesView */
        $sitesView = 'capell-admin::components.header.sites';
        /** @var view-string $lockdownBannerView */
        $lockdownBannerView = 'capell-admin::components.header.lockdown-banner';

        // Capell's styles, site switcher, lockdown banner and record heading extensions, on Capell's screens only.
        $panel
            ->renderHook(
                name: PanelsRenderHook::STYLES_BEFORE,
                hook: fn (): string => CapellScreen::isCurrent() ? $this->stylesheets(AdminServiceProvider::CSS_ADMIN_ASSET_ID) : '',
            )
            ->renderHook(
                name: PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                hook: fn (): ?View => CapellScreen::isCurrent()
                    ? view($sitesView, [
                        'sites' => SiteLoader::getSites(toChooseFrom: true),
                        // The site whose roles apply here, which on a record's screen is the record's own.
                        'activeSiteId' => (int) (PermissionTeamContext::activeTeamId() ?? session('capell.current_site_id', 0)),
                        'offersEverySite' => resolve(SitePermissionScopeResolver::class)->maySeeEverySite(auth()->user()),
                        // The host's header has no Tools menu to hold the switcher on a small screen.
                        'onSmallScreens' => true,
                    ])
                    : null,
            )
            ->renderHook(
                name: PanelsRenderHook::BODY_START,
                hook: fn (): ?View => CapellScreen::isCurrent() ? view($lockdownBannerView) : null,
            )
            ->renderHook(
                name: PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
                hook: fn (): mixed => CapellScreen::isCurrent() ? EditRecordAfterHeading::render() : null,
            );
        $this->autosavePageEditor($panel);
        $this->keepTypedWork($panel);
        $this->loadFormScript($panel);
    }

    /**
     * The script that keeps an upload box from undoing newer changes, and what is typed when the sign-in has ended, on
     * every screen that can hold a Capell form.
     * In the head, so it is there before Livewire starts, and moving on without a reload waits for it.
     */
    private function loadFormScript(Panel $panel): void
    {
        $panel->routes(SignedInAgainController::registerRoute(...));
        $panel->renderHook(
            name: PanelsRenderHook::HEAD_END,
            hook: function (): string {
                if (! FilamentFacade::auth()->check() || ($this->embedded && ! CapellScreen::isCurrent())) {
                    return '';
                }

                foreach (FilamentAsset::getScripts(['capell-admin']) as $script) {
                    if ($script->getId() === 'keep-newer-state') {
                        return $script->getHtml()->toHtml();
                    }
                }

                return '';
            },
        );

        // What that script says when the sign-in has ended. Outside every form, so nothing draws it again.
        $panel->renderHook(
            name: PanelsRenderHook::BODY_END,
            hook: fn (): ?View => FilamentFacade::auth()->check() && (! $this->embedded || CapellScreen::isCurrent())
                ? view('capell-admin::components.signed-out-notice', [
                    'check' => SignedInAgainController::url($panel),
                    'signIn' => $panel->getLoginUrl(),
                ])
                : null,
        );
    }

    /** On every screen with {@see KeepsTypedWork}: the line that says when the words were kept, and the question to who comes back. */
    private function keepTypedWork(Panel $panel): void
    {
        $hooks = [
            PanelsRenderHook::PAGE_HEADER_HEADING_AFTER => 'capell-admin::filament.pages.typed-work',
            PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE => 'capell-admin::filament.pages.typed-work-left',
        ];

        foreach ($hooks as $name => $view) {
            $panel->renderHook(
                name: $name,
                hook: function () use ($view): ?View {
                    $screen = Livewire::current();

                    return $screen instanceof Component && method_exists($screen, 'typedWorkNotice')
                        ? view($view, ['notice' => $screen->typedWorkNotice()])
                        : null;
                },
            );
        }

        Event::listen(RecordSaved::class, static function (mixed ...$event): void {
            $screen = $event['page'] ?? $event[2] ?? null;

            if (is_object($screen) && method_exists($screen, 'forgetTypedWork')) {
                $screen->forgetTypedWork();
            }
        });
    }

    /** The page editor's badge beside the name, and the timer that autosaves a few seconds after typing stops. */
    private function autosavePageEditor(Panel $panel): void
    {
        $panel->renderHook(
            name: PanelsRenderHook::PAGE_HEADER_HEADING_AFTER,
            hook: function (): ?View {
                $editor = Livewire::current();

                return $editor instanceof EditPage
                    ? view('capell-admin::filament.pages.page-editor-autosave', [
                        'standing' => $editor->standing(),
                        'preview' => $editor->previewBadge(),
                        'hasPreview' => $editor->hasPreview(),
                        'kept' => $editor->keptWork(),
                        'problem' => $editor->workNotKept(),
                    ])
                    : null;
            },
            scopes: EditPage::class,
        );

        $panel->renderHook(
            name: PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
            hook: function (): ?View {
                $editor = Livewire::current();
                $record = $editor instanceof EditPage ? $editor->getRecord() : null;

                return $record instanceof Model
                    ? view('capell-admin::filament.pages.page-unsaved-work', [
                        'pageId' => (int) $record->getKey(),
                        'recordClass' => $record::class,
                        'currentContext' => $editor->scratchDraftContext,
                    ])
                    : null;
            },
            scopes: EditPage::class,
        );
    }

    /**
     * Capell's own screens ask before typed work is left behind, whoever made the panel. The
     * application's other screens keep the panel's setting: one that asks everywhere still does.
     */
    private function askBeforeUnsavedChangesAreLost(Panel $panel): void
    {
        if (! $panel->hasUnsavedChangesAlerts()) {
            $panel->unsavedChangesAlerts(CapellScreen::isCurrent(...));
        }
    }

    /**
     * Save and Cancel stay at the foot of the window until the end of a long form is in view. The
     * page editor opts out, as its Save is in the header. Filament keeps this setting for every
     * panel in the process, so it goes back after the request for an application's other panels.
     */
    private function keepSaveInView(): void
    {
        $before = BasePage::$formActionsAreSticky;

        BasePage::stickyFormActions();
        app()->terminating(static fn () => BasePage::stickyFormActions($before));
    }

    private function bootEmbedded(): void
    {
        resolve(AdminRuntimeActivator::class)->activate();

        $this->wrapHostNavigationManager();

        // Capell's defaults apply to Capell's own tables and detail views, never to the host's.
        Table::configureUsing(function (Table $table): void {
            if (CapellScreen::isCapellObject($table->getLivewire())) {
                $this->applyDefaultSort($table);
                $this->applyDateFormats($table);
            }
        });
        // An application may start a panel again, or a second one, in the same request.
        if (app()->bound(self::FORGET_EMBEDDED_SCHEMA_DATES)) {
            resolve(self::FORGET_EMBEDDED_SCHEMA_DATES)();
        }

        app()->instance(self::FORGET_EMBEDDED_SCHEMA_DATES, Schema::configureUsing(function (Schema $schema): void {
            $this->applyDateFormats($schema, onlyOnCapellScreens: true);
        }));

        $this->configureCreateActions();
    }

    /**
     * Capell's resources and pages would otherwise add themselves to the sidebar in Capell's own
     * groups. The wrapper drops only those items; the host's navigation is passed through as it is.
     */
    private function wrapHostNavigationManager(): void
    {
        if (app()->bound(self::EMBEDDED_NAVIGATION_MARKER)) {
            return;
        }

        app()->instance(self::EMBEDDED_NAVIGATION_MARKER, true);
        app()->extend(NavigationManager::class, static function (NavigationManager $manager): NavigationManager {
            if ($manager instanceof EmbeddedNavigationManager) {
                return $manager;
            }

            $panel = FilamentFacade::getCurrentOrDefaultPanel();
            $plugin = $panel instanceof Panel && $panel->hasPlugin(self::ID) ? $panel->getPlugin(self::ID) : null;

            return $plugin instanceof self && $plugin->isEmbedded() ? new EmbeddedNavigationManager($manager) : $manager;
        });
    }

    private function registeredOn(Panel $panel): self
    {
        if (! $panel->hasPlugin(self::ID)) {
            return $this;
        }

        $plugin = $panel->getPlugin(self::ID);

        return $plugin instanceof self ? $plugin : $this;
    }

    /**
     * Tables and detail views write dates as the rest of Capell does. Filament's own formats
     * are replaced; an application that set a format of its own keeps it.
     */
    private function applyDateFormats(Table|Schema $container, bool $onlyOnCapellScreens = false): void
    {
        // A detail view may be made before it is given its screen, so whose screen it is on is asked
        // when a date is written.
        $format = static fn (string $capell, string $filament): string|Closure => $onlyOnCapellScreens
            ? static fn (Schema $schema): string => CapellScreen::isCapellObject(self::screenOf($schema)) ? $capell : $filament
            : $capell;

        if ($container->getDefaultDateDisplayFormat() === 'M j, Y') {
            $container->defaultDateDisplayFormat($format(DisplayDate::dateFormat(), 'M j, Y'));
        }

        if ($container->getDefaultDateTimeDisplayFormat() === 'M j, Y H:i:s') {
            $container->defaultDateTimeDisplayFormat($format(DisplayDate::dateTimeFormat(), 'M j, Y H:i:s'));
        }
    }

    private function applyDefaultSort(Table $table): void
    {
        $table->defaultSort(function (BuilderContract $query, string $direction) use ($table): BuilderContract {
            $model = $query->getModel();

            if ($model->usesTimestamps()) {
                return $query->orderBy($model->qualifyColumn('updated_at'), 'desc');
            }

            $column = $table->getColumn('name') instanceof Column ? 'name' : $model->getKeyName();
            $sortDirection = $direction === 'asc' ? 'asc' : 'desc';

            return $query->orderBy($model->qualifyColumn($column), $sortDirection);
        });
    }

    /**
     * Sections take the full width of the form they sit in. A section placed in a
     * multi-column grid otherwise shrinks to one column, which squeezes its fields.
     * A section that should share a row sets its own column span, which still wins.
     * A section inside another card (a section, tabs, a wizard or a repeater item)
     * drops its own card, so the form never shows cards inside cards.
     * Not applied when embedded, so a host panel's own forms keep their layout.
     */
    private function configureFormSections(): void
    {
        Section::configureUsing(function (Section $section): void {
            $section
                ->columnSpanFull()
                ->contained(static fn (Section $component): bool => ! SectionNesting::sitsInsideCard($component));
        });
    }

    private function configureCreateActions(): void
    {
        // Capell's own CreateAction subclass, so the host's create actions are not changed.
        CreateAction::configureUsing(function (CreateAction $action): void {
            $action->forceRenderAfterCreateAnother();
        });
    }

    private function workspaceRole(string $role): string
    {
        $configured = config('capell.roles.' . $role, $role);

        return is_string($configured) && $configured !== '' ? $configured : $role;
    }

    /** @return array<string, Action|Closure> */
    private function getUserMenuItems(): array
    {
        $items = [];

        foreach (array_keys(CapellAdmin::getUserMenuItemDefinitions()) as $key) {
            $items[$key] = fn (): Action => CapellAdmin::getUserMenuItems(auth()->user())[$key] ?? Action::make($key)->hidden();
        }

        return array_merge($items, [
            // The header keeps no unlabelled icons, so Tools open from here by name. Filament opens a dropdown on
            // mousedown; it is sent after this click finishes so the Tools menu's click-outside rule does not close it at once.
            'capell_tools' => Action::make('capell_tools')
                ->label(__('capell-admin::button.site_tools'))
                ->icon(Heroicon::OutlinedWrenchScrewdriver)
                ->alpineClickHandler("setTimeout(() => document.querySelector('[data-capell-tools-trigger]')?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, button: 0 })), 50)")
                // Only while the Tools menu can open: the trigger is in the page and its wrapper is shown at this width
                // (with only site rows to offer, the wrapper is hidden on large screens).
                ->extraAttributes([
                    'x-data' => "{ shown: false, check() { this.shown = document.querySelector('[data-capell-tools-trigger]')?.closest('[data-capell-tools]')?.offsetParent != null } }",
                    'x-init' => 'check()',
                    'x-on:resize.window' => 'check()',
                    'x-show' => 'shown',
                ]),
            'profile' => Action::make('profile')
                ->label(fn (): string => (string) data_get(auth()->user(), 'name', __('capell-admin::generic.profile')))
                ->url(function (): ?string {
                    $user = auth()->user();
                    if ($user === null || ! UserResource::can('update', $user)) {
                        return null;
                    }

                    return UserResource::getUrl('edit', ['record' => auth()->id()]);
                }),
        ]);
    }

    private function registerNavigationItems(Panel $panel): self
    {
        $panel->navigationItems(array_merge(
            $panel->getNavigationItems(),
            CapellAdmin::getNavigationItems(),
        ));

        return $this;
    }

    private function registerNavigationGroups(Panel $panel): self
    {
        $navigationGroups = new ReflectionProperty($panel, 'navigationGroups');
        $navigationGroups->setValue($panel, []);

        $panel->navigationGroups(CapellAdmin::getNavigationGroups());

        return $this;
    }

    private function registerConfigurators(): self
    {
        foreach (ConfiguratorTypeEnum::getAllConfigurators() as $type => $configurators) {
            foreach ($configurators as $configuratorClass) {
                CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::configurator(
                    class: $configuratorClass,
                    group: $type,
                    name: $configuratorClass::getKey(),
                ));
            }
        }

        return $this;
    }

    private function registerResources(Panel $panel): self
    {
        /** @var array<class-string<resource>> $resources */
        $resources = array_values(array_unique(array_merge(
            $this->filterPanelClasses($panel->getResources()),
            CapellAdmin::getAdminSurfaceRegistry()->resources(),
            $this->discoverInstalledPackageFilamentResources(),
        )));

        if (InstallMode::isEmbedded()) {
            // The host's users and roles stay the host's to manage, on every panel that adds Capell.
            $resources = array_values(array_diff($resources, [UserResource::class, RoleResource::class]));
        }

        $this->replacePanelResources($panel, $this->filterPanelClasses($resources));

        return $this;
    }

    private function registerWidgets(Panel $panel): self
    {
        /** @var list<class-string<Widget>> $widgets */
        $widgets = CapellAdmin::getAdminSurfaceRegistry()->widgets();

        if ($this->embedded) {
            // Capell's pages still render their widgets, but the host's dashboard does not gain them.
            $panel->livewireComponents($widgets);

            return $this;
        }

        $existing = array_map(
            static fn (string|WidgetConfiguration $widget): string => is_string($widget) ? $widget : $widget->widget,
            $panel->getWidgets(),
        );
        $panel->widgets(array_values(array_diff($widgets, $existing)));

        return $this;
    }

    /**
     * @template T of object
     *
     * @param  array<class-string<T>>  $classes
     * @return list<class-string<T>>
     */
    private function filterPanelClasses(array $classes): array
    {
        return array_values(collect($classes)
            ->filter(static fn (string $class): bool => class_exists($class))
            ->filter(static fn (string $class): bool => ! method_exists($class, 'shouldRegisterWithPanel')
                || $class::shouldRegisterWithPanel())
            ->values()
            ->all());
    }

    /**
     * @param  list<class-string<resource>>  $resources
     */
    private function replacePanelResources(Panel $panel, array $resources): void
    {
        $panelResources = new ReflectionProperty($panel, 'resources');
        $previous = array_values(array_unique($panelResources->getValue($panel)));
        $panelResources->setValue($panel, $resources);

        // Panel::resources() would append rather than replace, so it cannot be used here.
        // A cached component manifest already carries the cluster membership.
        if (! $panel->hasCachedComponents()) {
            $this->synchroniseResourceClusters($panel, $previous, $resources);
        }
    }

    /**
     * Keep Filament's cluster membership in step with a replaced resource list. Panel::resources()
     * is the only thing that fills it, and Cluster::shouldRegisterNavigation() reads it, so a
     * resource set directly on the panel would leave its cluster without navigation.
     *
     * @param  list<class-string<resource>>  $previous
     * @param  list<class-string<resource>>  $resources
     */
    private function synchroniseResourceClusters(Panel $panel, array $previous, array $resources): void
    {
        $property = new ReflectionProperty($panel, 'clusteredComponents');

        /** @var array<class-string, list<class-string>> $clustered */
        $clustered = $property->getValue($panel);

        foreach (array_diff($previous, $resources) as $removed) {
            $cluster = $this->resourceCluster($removed);

            if ($cluster !== null && isset($clustered[$cluster])) {
                $clustered[$cluster] = array_values(array_diff($clustered[$cluster], [$removed]));
            }
        }

        foreach ($resources as $resource) {
            $cluster = $this->resourceCluster($resource);

            if ($cluster !== null && ! in_array($resource, $clustered[$cluster] ?? [], true)) {
                $clustered[$cluster][] = $resource;
            }
        }

        $property->setValue($panel, $clustered);
    }

    /**
     * @param  class-string<resource>  $resource
     * @return class-string|null
     */
    private function resourceCluster(string $resource): ?string
    {
        $cluster = $resource::getCluster();

        return is_string($cluster) && $cluster !== '' ? $cluster : null;
    }

    private function registerSettings(Panel $panel): self
    {
        $panel->sidebarCollapsibleOnDesktop(fn (): bool => CapellAdmin::settings()->sidebar_collapsible->isCollapsibleOnDesktop())
            ->sidebarFullyCollapsibleOnDesktop(fn (): bool => CapellAdmin::settings()->sidebar_collapsible->isFullyCollapsibleOnDesktop())
            // Sub-navigation (cluster pages, resource sections) shows as tabs above the
            // content, so tables keep the full width instead of sharing it with a side menu.
            ->subNavigationPosition(SubNavigationPosition::Top);

        return $this;
    }

    private function registerInstalledPackageAdminProviders(): self
    {
        foreach (CapellCore::getInstalledPackages() as $package) {
            $adminProvider = $this->resolveAdminProviderClass($package);
            if ($adminProvider === null) {
                continue;
            }

            if ($this->isProviderLoaded($adminProvider)) {
                continue;
            }

            app()->register($adminProvider);
        }

        return $this;
    }

    /**
     * @return class-string<ServiceProvider>|null
     */
    private function resolveAdminProviderClass(PackageData $package): ?string
    {
        $provider = $package->serviceProviderClass;

        if ($provider === null) {
            return null;
        }

        $adminProvider = (string) str($provider)
            ->beforeLast('\\')
            ->append('\\AdminServiceProvider');

        if (! is_subclass_of($adminProvider, ServiceProvider::class)) {
            return null;
        }

        /** @var class-string<ServiceProvider> $adminProvider */
        return $adminProvider;
    }

    private function isProviderLoaded(string $provider): bool
    {
        if (app()->providerIsLoaded($provider)) {
            return true;
        }

        return array_key_exists($provider, app()->getLoadedProviders());
    }

    /**
     * @return list<class-string<FilamentPage>>
     */
    private function discoverInstalledPackageFilamentPages(): array
    {
        $pages = $this->discoverInstalledPackageFilamentClasses(
            subPath: 'Filament/Pages',
            pattern: '*Page.php',
            baseClass: FilamentPage::class,
        );
        $pages = array_values(array_filter(
            $pages,
            fn (string $page): bool => ! is_subclass_of($page, AbstractPackageSettingsPage::class)
                && ! is_subclass_of($page, FilamentSettingsPage::class),
        ));

        // A cluster is a page with its own route that its resources link to, so it has to
        // be on the panel before the panel routes are built, like every other package page.
        $clusters = $this->discoverInstalledPackageFilamentClasses(
            subPath: 'Filament/Clusters',
            pattern: '*Cluster.php',
            baseClass: Cluster::class,
        );

        foreach ([...$pages, ...$clusters] as $page) {
            CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page($page));
        }

        /** @var list<class-string<FilamentPage>> $registeredPages */
        $registeredPages = CapellAdmin::getAdminSurfaceRegistry()->pages();

        return $registeredPages;
    }

    /**
     * @return list<class-string<resource>>
     */
    private function discoverInstalledPackageFilamentResources(): array
    {
        $resources = $this->discoverInstalledPackageFilamentClasses(
            subPath: 'Filament/Resources',
            pattern: '*/*Resource.php',
            baseClass: Resource::class,
        );

        $registry = CapellAdmin::getAdminSurfaceRegistry();
        $alreadyRegistered = $registry->resources();

        foreach ($resources as $resource) {
            $type = (string) str(class_basename($resource))->beforeLast('Resource');

            if ($type === '') {
                continue;
            }

            $contribution = AdminSurfaceContributionData::resource(
                class: $resource,
                group: $type,
            );

            // A package that registered this resource under its own group and name already has the receipt its
            // manifest declares. The derived group stays as a lookup alias, registered without a second receipt
            // that the extension contract audit would report as undeclared.
            if (in_array($resource, $alreadyRegistered, true)) {
                $registry->register($contribution);

                continue;
            }

            CapellAdmin::contributeToAdminSurface($contribution);
        }

        /** @var list<class-string<resource>> $registeredResources */
        $registeredResources = CapellAdmin::getAdminSurfaceRegistry()->resources();

        return $registeredResources;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $baseClass
     * @return list<class-string<T>>
     */
    private function discoverInstalledPackageFilamentClasses(string $subPath, string $pattern, string $baseClass): array
    {
        $filesystem = resolve(Filesystem::class);
        $classes = [];

        foreach (CapellCore::getInstalledPackages() as $package) {
            // Admin's own built-ins are registered from ResourceEnum/PageEnum
            // by AdminRuntimeActivator. Discovering this package as an
            // installed extension registers the same key a second time.
            if ($package->name === AdminServiceProvider::$packageName) {
                continue;
            }

            if (! is_string($package->path)) {
                continue;
            }

            // Core keeps a package off while something it requires is off, so the policies of its screens are
            // missing and each screen would answer with an error.
            if (FindUnmetPackageRequirementsAction::run($package) !== []) {
                continue;
            }

            $namespace = $this->resolvePackageNamespace($package);

            if ($namespace === null) {
                continue;
            }

            $directory = $package->path . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $subPath);

            if (! $filesystem->isDirectory($directory)) {
                continue;
            }

            foreach ($filesystem->glob($directory . DIRECTORY_SEPARATOR . $pattern) as $path) {
                $class = $this->classFromPackagePath($namespace, $package->path, $path);
                if ($class === null) {
                    continue;
                }

                if (! is_subclass_of($class, $baseClass)) {
                    continue;
                }

                $reflection = new ReflectionClass($class);

                if ($reflection->isAbstract()) {
                    continue;
                }

                /** @var class-string<T> $class */
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    private function resolvePackageNamespace(PackageData $package): ?string
    {
        $provider = $package->serviceProviderClass;

        if ($provider === null) {
            return null;
        }

        if (str_contains($provider, '\\Providers\\')) {
            return (string) str($provider)->before('\\Providers\\');
        }

        return (string) str($provider)->beforeLast('\\');
    }

    private function classFromPackagePath(string $namespace, string $packagePath, string $path): ?string
    {
        $class = $this->classNameFromPackagePath($namespace, $packagePath, $path);

        if ($class === null || ! class_exists($class)) {
            return null;
        }

        /** @var class-string $class */
        return $class;
    }

    private function classNameFromPackagePath(string $namespace, string $packagePath, string $path): ?string
    {
        $sourcePath = realpath($packagePath . DIRECTORY_SEPARATOR . 'src');
        $realPath = realpath($path);

        if (! is_string($sourcePath) || ! is_string($realPath)) {
            return null;
        }

        $relativePath = str($realPath)
            ->after($sourcePath . DIRECTORY_SEPARATOR)
            ->replace([DIRECTORY_SEPARATOR, '.php'], ['\\', ''])
            ->toString();

        $class = $namespace . '\\' . $relativePath;

        return $class === $namespace . '\\' ? null : $class;
    }
}
