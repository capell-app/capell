<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Capell\Admin\Actions\Pages\ResolveContentLockRecordAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class SitePermissionScopeResolver
{
    /** What the switcher sends as `site` to leave the chosen site. */
    public const string EVERY_SITE = 'all';

    public function permissionTeamId(Request $request): ?int
    {
        $user = $request->user();

        return $user instanceof Authenticatable && SiteAccess::forActor($user)->isGlobal()
            ? null
            : $this->resolveSiteId($request);
    }

    public function syncSessionSite(Request $request, ?Authenticatable $user): void
    {
        $requestedSiteId = $this->requestedSiteId($request);

        if ($request->query('site') === self::EVERY_SITE && $this->maySeeEverySite($user)) {
            $request->session()->forget('capell.current_site_id');

            return;
        }

        if ($requestedSiteId === null) {
            $this->startOnAnAssignedSite($request, $user);

            return;
        }

        $site = SiteAccess::forActor($user, acrossAssignedSites: true)->query(Site::class)->find($requestedSiteId);

        if ($site !== null && $this->actorBelongsToSite($user, $site)) {
            $request->session()->put('capell.current_site_id', $requestedSiteId);
        }
    }

    /** In a host's panel, somebody with a role on every site may go back from one site to all of them. */
    public function maySeeEverySite(mixed $user): bool
    {
        return InstallMode::isEmbedded()
            && $user instanceof Authenticatable
            && resolve(EmbeddedUserAccess::class)->worksOnEverySite($user);
    }

    private function resolveSiteId(Request $request): ?int
    {
        $isPreview = $request->routeIs('capell.admin.preview-record');

        if ($isPreview || $request->routeIs('capell-admin.api.pages.content-lock.*')) {
            $recordId = $request->route($isPreview ? 'record' : 'page');
            $type = $isPreview ? $request->route('type') : $request->query('type', 'page');
            if (is_string($recordId) && is_string($type)) {
                $record = ResolveContentLockRecordAction::run($type, $recordId);
                if ($record !== null) {
                    return (int) $record->getAttribute('site_id');
                }
            }
        }

        // 2. Route model has a site_id attribute (Page, Layout, Navigation, etc.)
        //    Checked FIRST — the record itself is authoritative and cannot be
        //    spoofed by the caller.
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Site) {
                return (int) $parameter->getKey();
            }

            // A model without a site (a theme, say) says nothing about the scope.
            if ($parameter instanceof Model && $parameter->hasAttribute('site_id')) {
                $siteId = $parameter->getAttribute('site_id');
                if ($siteId !== null) {
                    return (int) $siteId;
                }
            }
        }

        // Filament passes a record's page the key, not the model, so an embedded install looks the site up.
        $openedSiteId = InstallMode::isEmbedded() ? $this->openedRecordSiteId($request) : null;
        if ($openedSiteId !== null) {
            return $openedSiteId;
        }

        // 1. Explicit query / form parameter — only honoured when the user
        //    actually has a role on that site. This prevents `?site_id=<other>`
        //    from widening the Spatie team scope.
        $requestedSiteId = $this->requestedSiteId($request);

        if ($requestedSiteId !== null) {
            $user = $request->user();
            $site = SiteAccess::forActor($user, acrossAssignedSites: true)->query(Site::class)->find($requestedSiteId);

            if ($site !== null && $this->actorBelongsToSite($user, $site)) {
                return $requestedSiteId;
            }

            return null;
        }

        // 3. Session-selected site — persisted by the admin topbar switcher.
        $sessionSiteId = $request->hasSession() ? (int) $request->session()->get('capell.current_site_id', 0) : 0;
        $user = $request->user();

        if ($sessionSiteId > 0
            && $user !== null) {
            $site = SiteAccess::forActor($user, acrossAssignedSites: true)->query(Site::class)->find($sessionSiteId);

            if ($site !== null && $this->actorBelongsToSite($user, $site)) {
                return $sessionSiteId;
            }
        }

        // 4. User has exactly one site assignment — use it as the implicit scope
        $user = $request->user();

        if ($user !== null) {
            $siteIds = $this->resolveAssignedSiteIds($user);

            if ($siteIds->count() === 1) {
                return (int) $siteIds->first();
            }
        }

        return null;
    }

    /**
     * The site of the record a resource page opens, when the person has a role there. Without one the
     * record's site is ignored, and the record stays out of reach in the site they do work on.
     */
    private function openedRecordSiteId(Request $request): ?int
    {
        $route = $request->route();
        $page = $route?->getControllerClass();
        $key = $route?->parameter('record');

        if (! is_string($page) || ! is_subclass_of($page, ResourcePage::class) || (! is_string($key) && ! is_int($key))) {
            return null;
        }

        /** @var class-string<resource> $resource */
        $resource = $page::getResource();
        $model = $resource::getModel();
        $record = $model::query()->withoutGlobalScopes()
            ->where($resource::getRecordRouteKeyName() ?? new $model()->getRouteKeyName(), $key)
            ->first();

        $siteId = match (true) {
            $record instanceof Site => $record->getKey(),
            $record instanceof Model && $record->hasAttribute('site_id') => $record->getAttribute('site_id'),
            default => null,
        };

        return is_numeric($siteId) && SiteAccess::forActor($request->user(), acrossAssignedSites: true)->canSiteId((int) $siteId)
            ? (int) $siteId
            : null;
    }

    /**
     * Someone in an embedded install whose roles are all on certain sites works on one of them at a time.
     * Until they choose, that is the default site when it is theirs, or their first, and the header says so.
     */
    private function startOnAnAssignedSite(Request $request, ?Authenticatable $user): void
    {
        if (! InstallMode::isEmbedded() || ! $user instanceof Authenticatable || ! $request->hasSession()) {
            return;
        }

        $chosen = (int) $request->session()->get('capell.current_site_id', 0);
        $siteIds = $this->resolveAssignedSiteIds($user);

        if ($siteIds->contains($chosen) || SiteAccess::forActor($user)->allowedSiteIds() !== []) {
            return;
        }

        $start = SiteAccess::forActor($user, acrossAssignedSites: true)->query(Site::class)->orderByDesc('default')->orderBy('id')->value('id');

        if (is_numeric($start)) {
            $request->session()->put('capell.current_site_id', (int) $start);
        } else {
            $request->session()->forget('capell.current_site_id');
        }
    }

    private function actorBelongsToSite(?Authenticatable $actor, Site $site): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (SiteAccess::forActor($actor)->isGlobal()) {
            return true;
        }

        return $this->resolveAssignedSiteIds($actor)->contains($site->getKey());
    }

    /** @return Collection<int, int> */
    private function resolveAssignedSiteIds(Authenticatable $actor): Collection
    {
        return resolve(UserAccess::class)->assignedSiteIds($actor, acrossAllSites: true);
    }

    private function requestedSiteId(Request $request): ?int
    {
        $siteId = $request->integer('site') ?: $request->integer('site_id');

        return $siteId > 0 ? $siteId : null;
    }
}
