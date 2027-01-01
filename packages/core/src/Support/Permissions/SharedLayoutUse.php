<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A layout without a site is there for every site to use. A change to it shows on each page that uses it, so it takes the
 * right to make that change on each of their sites.
 */
final class SharedLayoutUse
{
    /** Whether a page uses the shared layout on a site where this person does not hold the permission. */
    public static function byAnotherSite(Authenticatable $actor, Layout $layout, string $permission): bool
    {
        // The stored site counts, and not one that a form is about to give it.
        if (! $layout->exists || $layout->getOriginal('site_id') !== null) {
            return false;
        }

        $id = $actor->getAuthIdentifier();
        $who = implode('|', [$actor::class, is_scalar($id) ? $id : '', PermissionTeamContext::activeTeamId(), $permission]);
        $ownSiteIds = AskedTogether::answer($layout, 'own sites|' . $who, static fn (): ?array => self::siteIdsWith($actor, $permission));

        if ($ownSiteIds === null) {
            return false;
        }

        $used = AskedTogether::answer(
            $layout,
            'used outside|' . implode(',', $ownSiteIds),
            static fn (array $layoutIds): array => self::usedOutside($layoutIds, $ownSiteIds),
        );

        return in_array($layout->getKey(), $used, true);
    }

    /**
     * The open site, and every other site this person is assigned to and holds the permission on. Null for somebody with all
     * sites, and on an install with one site, where there is no other one to ask about. A deleted site shows nothing and
     * nobody can be given a role on it, so it holds nobody back.
     *
     * @return list<int>|null
     */
    private static function siteIdsWith(Authenticatable $actor, string $permission): ?array
    {
        if (SiteAccess::forActor($actor)->isGlobal() || Site::query()->withoutGlobalScopes()->offset(1)->limit(1)->doesntExist()) {
            return null;
        }

        $access = resolve(UserAccess::class);
        $open = $access->assignedSiteIds($actor);
        $elsewhere = $access->assignedSiteIds($actor, acrossAllSites: true)->diff($open)->filter(
            static fn (int $siteId): bool => PermissionTeamContext::run(
                $siteId,
                static fn (): bool => $access->hasPermission($actor, $permission),
                $actor instanceof Model ? $actor : null,
            ),
        );

        $deleted = Site::query()->withoutGlobalScopes()->whereNotNull('deleted_at')->pluck('id')->map(static fn (mixed $id): int => (int) $id);

        return array_values($open->merge($elsewhere)->merge($deleted)->unique()->sort()->all());
    }

    /**
     * @param  list<int|string>  $layoutIds
     * @param  list<int>  $ownSiteIds
     * @return list<int>
     */
    private static function usedOutside(array $layoutIds, array $ownSiteIds): array
    {
        $layouts = Layout::query()->withoutGlobalScopes();
        $tables = [];

        $layouts->whereKey($layoutIds)->whereNull($layouts->qualifyColumn('site_id'))->where(
            static function (Builder $used) use ($layouts, $ownSiteIds, &$tables): void {
                foreach (CapellCore::getPageVariationModels() as $class) {
                    $page = new $class;

                    if (in_array($page->getTable(), $tables, true)) {
                        continue;
                    }

                    $tables[] = $page->getTable();

                    // A page in the bin counts as well: it can come back.
                    $used->orWhereExists($class::query()->withoutGlobalScopes()
                        ->whereColumn($page->qualifyColumn('layout_id'), $layouts->qualifyColumn('id'))
                        ->whereNotIn($page->qualifyColumn('site_id'), $ownSiteIds)
                        ->toBase());
                }
            },
        );

        return array_values($tables === [] ? [] : $layouts->pluck($layouts->qualifyColumn('id'))->map(static fn (mixed $id): int => (int) $id)->all());
    }
}
