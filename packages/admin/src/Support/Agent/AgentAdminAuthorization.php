<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Agent;

use Capell\Admin\Data\Agent\AgentAdminToolInvocationData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

final class AgentAdminAuthorization
{
    public function site(Authenticatable $user, int $siteId): Site
    {
        $access = SiteAccess::forActor($user);
        throw_unless($access->canSiteId($siteId), AuthorizationException::class);
        $site = $access->query(Site::class)->findOrFail($siteId);
        Gate::forUser($user)->authorize('view', $site);

        return $site;
    }

    public function page(AgentAdminToolInvocationData $invocation, string $ability): Page
    {
        $pageId = $invocation->payload['page_id'] ?? null;
        $page = SiteAccess::forActor($invocation->user)->query(Page::class)
            ->whereKey($pageId)
            ->where('site_id', $invocation->siteId)
            ->firstOrFail();

        Gate::forUser($invocation->user)->authorize($ability, $page);

        return $page;
    }

    /**
     * The page a tool is about to change in place. Someone who may update it but
     * not publish it cannot change a page visitors see when an installed package
     * can stage edits for review (see PageReviewGuard): the change would reach
     * visitors with no review.
     */
    public function pageForWrite(AgentAdminToolInvocationData $invocation): Page
    {
        $page = $this->page($invocation, 'update');

        throw_if(
            PageReviewGuard::requiresReview($invocation->user, $page),
            AuthorizationException::class,
            (string) __('capell-admin::agent.page_needs_review'),
        );

        return $page;
    }

    public function term(AgentAdminToolInvocationData $invocation): Term
    {
        $termId = $invocation->payload['term_id'] ?? null;
        $term = SiteAccess::forActor($invocation->user)->query(Term::class)
            ->whereKey($termId)
            ->whereHas('taxonomy', static fn (Builder $query): Builder => $query->where('site_id', $invocation->siteId))
            ->with(['taxonomy', 'propertyValues.propertyDefinition.propertySet'])
            ->firstOrFail();

        $this->site($invocation->user, $invocation->siteId);

        return $term;
    }

    public function canViewPages(Authenticatable $user, int $siteId): bool
    {
        try {
            $this->site($user, $siteId);

            return Gate::forUser($user)->allows('viewAny', Page::class);
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }

    public function canUpdatePages(Authenticatable $user, int $siteId): bool
    {
        try {
            $this->site($user, $siteId);

            return CapellAbility::allowsFor($user, ResourceEnum::Page->permission('update'));
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }

    public function canUpdateSite(Authenticatable $user, int $siteId): bool
    {
        try {
            $site = $this->site($user, $siteId);

            return Gate::forUser($user)->allows('update', $site);
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }

    /**
     * Core and Admin settings are process-wide settings, so site-scoped
     * update permission must not expose this write surface.
     */
    public function canUpdateGlobalSettings(Authenticatable $user, int $siteId): bool
    {
        try {
            $this->site($user, $siteId);

            return resolve(UserAccess::class)->isGlobalAdministrator($user);
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }

    public function canViewBlueprints(Authenticatable $user, int $siteId): bool
    {
        try {
            $this->site($user, $siteId);

            return CapellAbility::allowsFor($user, ResourceEnum::Blueprint->permission('view_any'));
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        }
    }
}
