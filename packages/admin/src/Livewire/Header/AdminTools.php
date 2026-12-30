<?php

declare(strict_types=1);

namespace Capell\Admin\Livewire\Header;

use Capell\Admin\Actions\ActivateLockdownAction;
use Capell\Admin\Actions\Cache\QueueFrontendBuildAction;
use Capell\Admin\Actions\DeactivateLockdownAction;
use Capell\Admin\Contracts\AdminTools\AdminToolItem;
use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Capell\Admin\Enums\AdminHeaderItemEnum;
use Capell\Admin\Enums\ListenerEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\AdminTools\AdminToolRegistry;
use Capell\Admin\Support\Loader\SiteLoader;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Exceptions\QueueConnectionNotReadyException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Registries\TaggedProviderRegistry;
use Capell\Core\Support\Security\LockdownStore;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class AdminTools extends Component
{
    public bool $lockdownActive = false;

    /** The page the menu was rendered on, so site switch links still point there after a Livewire update. */
    #[Locked]
    public string $pageUrl = '';

    protected string $view = 'capell-admin::livewire.header.admin-tools';

    public function mount(): void
    {
        // Actions enforce assertGlobalAdmin() individually; mount must not throw
        // or it 403s the whole page render for non-super-admin users.
        $this->refreshLockdownState();
        $this->pageUrl = request()->fullUrl();
    }

    public function rebuildSite(): void
    {
        $this->assertGlobalAdmin();

        if ($this->siteTree()) {
            Notification::make('page_tree')
                ->status('warning')
                ->title(__('capell-admin::message.fixed_page_tree'))
                ->send();

            return;
        }

        CapellCore::subscriberManager()->notifySubscribers(ListenerEnum::SiteTreeRebuilt, $this);

        Notification::make('success')
            ->title(__('capell-admin::message.rebuild_site_no_errors'))
            ->send();

        $this->successResponse(
            name: 'rebuild_site',
            title: __('capell-admin::generic.site_rebuilt'),
            body: __('capell-admin::message.rebuild_site_no_errors'),
        );
    }

    public function buildFrontend(): void
    {
        $this->assertGlobalAdmin();

        try {
            $result = QueueFrontendBuildAction::run();
        } catch (QueueConnectionNotReadyException $queueConnectionNotReadyException) {
            $this->successResponse(
                name: 'build_frontend',
                title: __('capell-admin::message.frontend_build_queue_unavailable'),
                body: $queueConnectionNotReadyException->getMessage(),
                type: 'danger',
            );

            return;
        }

        $this->successResponse(
            name: 'build_frontend',
            title: $result->getLabel(),
            body: __('capell-admin::message.frontend_build_queued_body'),
            type: $result->queued() ? 'success' : 'warning',
        );
    }

    public function clearCache(): void
    {
        $this->assertGlobalAdmin();

        Artisan::call('capell:admin-clear-cache');

        $this->successResponse(
            name: 'clear_cache',
            title: __('capell-admin::message.page_cache_deleted'),
        );
    }

    public function enableLockdown(): void
    {
        $this->assertGlobalAdmin();

        $user = Filament::auth()->user();
        throw_if(! $user instanceof Authenticatable, AuthenticationException::class);

        try {
            ActivateLockdownAction::run($user, Filament::getCurrentOrDefaultPanel()?->getAuthGuard());
        } catch (Throwable $throwable) {
            $this->successResponse(
                name: 'lockdown_failed',
                title: __('capell-admin::message.lockdown_failed'),
                body: FailureReason::of($throwable)->sentence,
                type: 'danger',
            );

            return;
        }

        $this->refreshLockdownState();
        $this->dispatch('capell-lockdown-state-changed', active: true);

        $this->successResponse(
            name: 'lockdown_enabled',
            title: config('capell.multi_node', false)
                ? __('capell-admin::message.lockdown_enabled') . ' ' . __('capell-admin::message.lockdown_multi_node_cache_warning')
                : __('capell-admin::message.lockdown_enabled'),
            type: 'danger',
        );
    }

    public function disableLockdown(): void
    {
        $this->assertGlobalAdmin();

        DeactivateLockdownAction::run();
        $this->refreshLockdownState();
        $this->dispatch('capell-lockdown-state-changed', active: false);

        $this->successResponse(
            name: 'lockdown_disabled',
            title: __('capell-admin::message.lockdown_disabled'),
        );
    }

    /** @return iterable<AdminToolItem> */
    public function tools(): iterable
    {
        return resolve(AdminToolRegistry::class)->all();
    }

    /**
     * Rows every admin user may see, above the administrator tools: the apps grid and package entries
     * such as an AI assistant, each unless the site has switched it off.
     *
     * @return list<string>
     */
    public function headerMenuRows(): array
    {
        $settings = CapellAdmin::settings();
        $rows = [];

        foreach (TaggedProviderRegistry::resolveTagged(app(), HeaderMenuItem::TAG, HeaderMenuItem::class) as $item) {
            if (! $settings->showsHeaderItem($item->key())) {
                continue;
            }

            $markup = $item->render();

            if (trim($markup) !== '') {
                $rows[] = $markup;
            }
        }

        return $rows;
    }

    /**
     * Sites for the Preview site and site switcher rows shown in Tools below lg, where the header has no room
     * for them; empty when the site has switched Preview site off.
     *
     * @return Collection<int, Site>
     */
    public function siteRows(): Collection
    {
        if (! Filament::auth()->check() || ! CapellAdmin::settings()->showsHeaderItem(AdminHeaderItemEnum::SitePreview->value)) {
            return new Collection;
        }

        $sites = SiteLoader::getSites(toChooseFrom: true);
        $onlySite = $sites->count() === 1 ? $sites->first() : null;

        // A single site with no domain has nothing to preview and nothing to switch to.
        if ($onlySite instanceof Site && $onlySite->defaultDomain === null && $onlySite->siteDomains->isEmpty()) {
            return new Collection;
        }

        return $sites;
    }

    public function currentSiteId(): int
    {
        $query = [];
        parse_str((string) parse_url($this->pageUrl, PHP_URL_QUERY), $query);
        $site = $query['site'] ?? null;

        return is_numeric($site) && (int) $site > 0 ? (int) $site : (int) session('capell.current_site_id', 0);
    }

    public function siteSwitchUrl(int|string $siteId): string
    {
        $url = $this->pageUrl !== '' ? $this->pageUrl : url()->current();
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $query['site'] = $siteId;

        return strtok($url, '?') . '?' . http_build_query($query);
    }

    public function showsApps(): bool
    {
        return Filament::auth()->check()
            && CapellAdmin::settings()->showsHeaderItem(AdminHeaderItemEnum::Apps->value);
    }

    public function canViewTools(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && $this->isGlobalAdministrator($user);
    }

    public function render(): View
    {
        /** @var view-string $view */
        $view = $this->view;

        return view($view);
    }

    public function siteTree(): bool
    {
        $this->assertGlobalAdmin();

        /** @var class-string<Page> $model */
        $model = Page::class;

        if (! $model::isBrokenWithoutPublish()) {
            return false;
        }

        RepairPageTreeAction::run();

        return true;
    }

    public function refreshLockdownState(): void
    {
        $this->lockdownActive = resolve(LockdownStore::class)->active();
    }

    private function successResponse(string $name, string $title, ?string $body = null, string $type = 'success'): void
    {
        Notification::make($name)
            ->status($type)
            ->title($title)
            ->body($body)
            ->send();

        $this->dispatch('close-dropdown', id: 'admin-tools-dropdown');
    }

    /**
     * Every action on this component performs a global, site-wide write
     * (rebuild tree, shell-out to npm build, regenerate static sites / sitemaps).
     * These are super-admin only.
     * Filament only renders the dropdown for global admins, but the
     * Livewire endpoint must re-enforce the check on every request.
     */
    private function assertGlobalAdmin(): void
    {
        $user = Filament::auth()->user();

        throw_if($user === null, AuthenticationException::class);

        throw_unless(resolve(LockdownStore::class)->canAccessAdmin($user, Filament::getCurrentOrDefaultPanel()?->getAuthGuard(), Filament::getCurrentOrDefaultPanel()?->getAuthGuard()), AuthorizationException::class);

        if ($this->isGlobalAdministrator($user)) {
            return;
        }

        throw new AuthorizationException;
    }

    private function isGlobalAdministrator(Authenticatable $user): bool
    {
        $access = resolve(UserAccess::class);
        $configured = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));
        $role = is_string($configured) && $configured !== '' ? $configured : 'super_admin';

        // Ask for the configured role by name first, so a remapped super-admin
        // role is honoured even when the User model decides isGlobalAdmin() itself.
        if ($access->managesRoles($user)) {
            return PermissionTeamContext::run(
                null,
                fn (): bool => $access->holdsAnyRole($user, $role),
                $user instanceof Model ? $user : null,
            );
        }

        return $access->isGlobalAdministrator($user);
    }
}
