<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Data\Users\PersonSiteRolesData;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * What one person can do on each site, for the top of their own page. The signed-in person
 * is only ever shown the sites they work on themselves.
 */
final readonly class PersonSiteRoles
{
    /** @param  list<PersonSiteRolesData>  $sites */
    private function __construct(
        private Model $person,
        private bool $superAdmin,
        private bool $seesEverySite,
        private int $siteCount,
        public array $sites,
    ) {}

    public static function seenBy(?Authenticatable $viewer, Model $person): self
    {
        $access = SiteAccess::forActor($viewer, acrossAssignedSites: true);
        $siteNames = $access->query(Site::class)->orderBy('name')->pluck('name', 'id')->all();
        // A super admin opens every site, so a role on one of them changes nothing.
        $superAdmin = $person instanceof Authenticatable && resolve(UserAccess::class)->isGlobalAdministrator($person);
        $held = $superAdmin ? [] : self::rolesBySite($person, array_keys($siteNames));
        $sites = [];

        foreach ($siteNames as $siteId => $siteName) {
            if (! isset($held[$siteId])) {
                continue;
            }

            // The sign-in role says nothing about what someone does, so it is named only when it is all they hold.
            $shown = array_filter($held[$siteId], static fn (string $name): bool => ! HiddenRoles::isHidden($name));

            $sites[] = new PersonSiteRolesData(
                siteId: (int) $siteId,
                siteName: (string) $siteName,
                roleIds: array_keys($held[$siteId]),
                roleNames: array_values($shown === [] ? $held[$siteId] : $shown),
            );
        }

        return new self($person, $superAdmin, $access->isGlobal(), count($siteNames), $sites);
    }

    /** @return list<int> */
    public function siteIds(): array
    {
        return array_map(static fn (PersonSiteRolesData $site): int => $site->siteId, $this->sites);
    }

    public function onSite(int $siteId): ?PersonSiteRolesData
    {
        return array_find($this->sites, static fn (PersonSiteRolesData $site): bool => $site->siteId === $siteId);
    }

    /** One line that says it all: "Editor on all 3 sites". */
    public function summary(): string
    {
        if ($this->superAdmin) {
            return (string) __('capell-admin::site_permissions.person.super_admin');
        }

        if ($this->sites === []) {
            return $this->seesEverySite
                ? (string) __('capell-admin::site_permissions.person.no_site')
                : (string) __('capell-admin::site_permissions.person.no_shared_site');
        }

        $groups = [];

        foreach ($this->sites as $site) {
            $groups[$site->rolesInWords()][] = $site->siteName;
        }

        return implode('. ', array_map($this->groupInWords(...), array_keys($groups), $groups)) . '.';
    }

    /**
     * Without roles per site, everything a person holds adds up on each of their sites, so a
     * weaker role on one site takes nothing away while they hold a stronger one. Said only when
     * it makes a difference.
     */
    public function rolesAddUpNotice(): ?string
    {
        if (resolve(PermissionRegistrar::class)->teams || $this->sites === []) {
            return null;
        }

        $names = array_merge(...array_map(static fn (PersonSiteRolesData $site): array => $site->roleNames, $this->sites));
        $all = array_values(array_unique([...$names, ...AccountWideRoles::namesForUser($this->person)]));

        if (array_all($this->sites, static fn (PersonSiteRolesData $site): bool => array_diff($all, $site->roleNames) === [])) {
            return null;
        }

        return (string) __('capell-admin::site_permissions.person.roles_add_up', ['roles' => RoleLabel::sentence($all)]);
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, array<int, string>> site id => role id => role name
     */
    private static function rolesBySite(Model $person, array $siteIds): array
    {
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = (string) config('permission.table_names.roles', 'roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $held = [];

        $rows = DB::table($pivot)
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_type', array_values(array_unique([$person::class, $person->getMorphClass()])))
            ->where($pivot . '.model_id', $person->getKey())
            ->whereIn($pivot . '.' . $team, $siteIds)
            ->orderBy($roles . '.name')
            ->get([$pivot . '.' . $team . ' as site_id', $roles . '.id as role_id', $roles . '.name as role_name']);

        foreach ($rows as $row) {
            $held[(int) $row->site_id][(int) $row->role_id] = (string) $row->role_name;
        }

        return $held;
    }

    /** @param  list<string>  $siteNames */
    private function groupInWords(string $roles, array $siteNames): string
    {
        $count = count($siteNames);

        return match (true) {
            $count === 1 => (string) __('capell-admin::site_permissions.person.on_site', ['roles' => $roles, 'site' => $siteNames[0]]),
            ! $this->seesEverySite => (string) __('capell-admin::site_permissions.person.on_shared_sites', ['roles' => $roles, 'count' => $count]),
            $count === $this->siteCount => (string) __('capell-admin::site_permissions.person.on_all_sites', ['roles' => $roles, 'count' => $count]),
            default => (string) __('capell-admin::site_permissions.person.on_some_sites', ['roles' => $roles, 'count' => $count, 'total' => $this->siteCount]),
        };
    }
}
