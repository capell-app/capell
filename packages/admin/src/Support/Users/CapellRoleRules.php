<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Enums\RolePreset;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;

/**
 * Who may give and take away Capell's own roles in an embedded install.
 *
 * Capell's owner may, on every site. An Administrator may on their own sites, never beyond what they hold there,
 * and only for people who already work on one of those sites: a site's people are otherwise the owner's to choose.
 * Nobody changes what they may do themselves.
 */
final readonly class CapellRoleRules
{
    public function __construct(
        private UserAccess $access,
        private RoleTemplatePermissions $templates,
    ) {}

    /** Whether the person may open the screen at all. */
    public function managesPeople(mixed $actor): bool
    {
        if ($this->isOwner($actor)) {
            return true;
        }

        return InstallMode::isEmbedded() && $actor instanceof User && $this->sites($actor) !== [];
    }

    public function isOwner(mixed $actor): bool
    {
        return InstallMode::isEmbedded() && $actor instanceof User && $this->access->isGlobalAdministrator($actor);
    }

    /** @return array<int, string> the sites the person may give roles on */
    public function sites(User $actor): array
    {
        return SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)
            ->orderBy('name')
            ->get()
            ->filter(fn (Site $site): bool => $this->managesPeopleOf($actor, $site))
            ->mapWithKeys(static fn (Site $site): array => [(int) $site->getKey() => (string) $site->name])
            ->all();
    }

    /** @param  Site|null  $site  null for every site */
    public function mayGive(User $actor, User $person, RolePreset $role, ?Site $site): bool
    {
        if (! InstallMode::isEmbedded() || $this->isSamePerson($actor, $person)) {
            return false;
        }

        if ($this->isOwner($actor)) {
            return true;
        }

        return $site instanceof Site
            && $this->runsWith($actor, $role, $site)
            && $this->visibleTo($actor)->where($this->about($person))->exists();
    }

    public function mayTakeAway(User $actor, RoleAssignment $assignment): bool
    {
        if (! InstallMode::isEmbedded() || $this->isAbout($assignment, $actor) || ! in_array($assignment->assignable_type, HostUserType::namesFor($actor), true)) {
            return false;
        }

        if ($this->isOwner($actor)) {
            return true;
        }

        $site = $assignment->site;

        return $site instanceof Site && $this->runsWith($actor, RolePreset::from($assignment->template->value), $site);
    }

    /** A role on a site that has been deleted can only be taken away: there is no site to give another one on. */
    public function mayChange(User $actor, RoleAssignment $assignment): bool
    {
        return ($assignment->site_id === null || $assignment->site instanceof Site) && $this->mayTakeAway($actor, $assignment);
    }

    /**
     * The roles somebody may see: all of them for the owner, those on their own sites for an Administrator. An
     * application can have a second kind of account, whose numbers mean other people, so only the actor's kind counts.
     *
     * @return Builder<RoleAssignment>
     */
    public function visibleTo(User $actor): Builder
    {
        $known = array_column(RolePreset::cases(), 'value');
        $roles = RoleAssignment::query()->whereIn('template', $known)->whereIn('assignable_type', HostUserType::namesFor($actor));

        return $this->isOwner($actor) ? $roles : $roles->whereIn('site_id', array_keys($this->sites($actor)));
    }

    public function isAbout(RoleAssignment $assignment, User $person): bool
    {
        return in_array($assignment->assignable_type, HostUserType::namesFor($person), true)
            && (string) $assignment->assignable_id === (string) $person->getKey();
    }

    /** The person manages this site's people and holds everything the role would give there. */
    private function runsWith(User $actor, RolePreset $role, Site $site): bool
    {
        return $this->managesPeopleOf($actor, $site) && PermissionTeamContext::run(
            $site->getKey(),
            fn (): bool => array_diff($this->templates->permissionsFor($role->template()), $this->access->permissionNames($actor) ?? []) === [],
            $actor,
        );
    }

    /** Asked in the site itself, whichever one the person has chosen to work on. */
    private function managesPeopleOf(User $actor, Site $site): bool
    {
        return PermissionTeamContext::run($site->getKey(), static fn (): bool => $actor->can('managePermissions', $site), $actor);
    }

    private function isSamePerson(User $actor, User $person): bool
    {
        return $actor::class === $person::class && (string) $actor->getKey() === (string) $person->getKey();
    }

    /** @return Closure(Builder<RoleAssignment>): Builder<RoleAssignment> */
    private function about(User $person): Closure
    {
        return static fn (Builder $query): Builder => $query
            ->whereIn('assignable_type', HostUserType::namesFor($person))
            ->where('assignable_id', (string) $person->getKey());
    }
}
