<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\ListsSiteRoles;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Override;

/**
 * Answers from Capell's own role assignments, for installs embedded in a host
 * panel. Only the three role templates can be held; the host's roles, permission
 * tables and User model traits are never read or written.
 *
 * Capell's owner is the person who is Administrator on every site and has the developer
 * tools switched on, as the installer leaves the account it is given. Everybody else
 * goes through the permissions a template holds.
 */
final readonly class EmbeddedUserAccess implements ListsSiteRoles, UserAccess
{
    /** The accounts are the application's, so being Capell's owner does not bring this one. */
    public const string ACT_AS_SOMEBODY_ELSE = 'impersonate_users';

    public function __construct(private RoleTemplatePermissions $templates) {}

    #[Override]
    public function managesRoles(?Authenticatable $user): bool
    {
        return $this->identity($user) !== null;
    }

    #[Override]
    public function isGlobalAdministrator(?Authenticatable $user): bool
    {
        // The switch is on the account itself, so for nearly everybody this asks the database nothing.
        if (! $user instanceof Model || ! DeveloperTools::switchedOnFor($user)) {
            return false;
        }

        return RequestReadMemo::remember(
            sprintf('embedded-owner:%s:%s', $user::class, (string) $user->getAuthIdentifier()),
            fn (): bool => $this->assignments($user)
                ?->whereNull('site_id')
                ->where('template', RoleTemplate::Administrator->value)
                ->exists() ?? false,
        );
    }

    /** @param  string|list<string>|object  $roles */
    #[Override]
    public function holdsAnyRole(?Authenticatable $user, mixed $roles): bool
    {
        $wanted = array_map($this->roleName(...), is_array($roles) ? $roles : [$roles]);
        $held = array_map(static fn (RoleTemplate $template): string => $template->value, $this->templatesInScope($user));

        return array_intersect(array_filter($wanted, is_string(...)), $held) !== [];
    }

    #[Override]
    public function roleNames(?Authenticatable $user): array
    {
        return array_map(static fn (RoleTemplate $template): string => $template->value, $this->templatesInScope($user));
    }

    /** Templates are not stored as role records, so there are none to return. */
    #[Override]
    public function rolesOnSite(?Authenticatable $user, Site $site): EloquentCollection
    {
        return new EloquentCollection;
    }

    #[Override]
    public function permissionNames(?Authenticatable $user): ?array
    {
        if ($this->identity($user) === null) {
            return null;
        }

        $names = [];

        foreach ($this->templatesInScope($user) as $template) {
            array_push($names, ...$this->templates->permissionsFor($template));
        }

        // The switch carries the screens every site shares, whichever role goes with it.
        if (DeveloperTools::switchedOnFor($user)) {
            array_push($names, ...$this->templates->developerToolPermissions());
        }

        return array_values(array_unique($names));
    }

    #[Override]
    public function managesPermissions(?Authenticatable $user): bool
    {
        return $this->identity($user) !== null;
    }

    #[Override]
    public function hasPermission(?Authenticatable $user, string $permission, ?string $guard = null): bool
    {
        if ($permission !== self::ACT_AS_SOMEBODY_ELSE && $this->isGlobalAdministrator($user)) {
            return true;
        }

        return in_array($permission, $this->permissionNames($user) ?? [], true);
    }

    #[Override]
    public function assignedSiteIds(?Authenticatable $user, bool $acrossAllSites = false): Collection
    {
        $assignments = $this->assignments($user);

        if (! $assignments instanceof Builder) {
            return new Collection;
        }

        $global = (clone $assignments)->whereNull('site_id')->exists();

        // With no site chosen, a role given on every site covers every site. A role given on one
        // site needs that site to be chosen, or what it allows there would count on the others.
        $noneChosen = $global && PermissionTeamContext::activeTeamId() === null;

        if (! $acrossAllSites && ! $noneChosen) {
            $active = $this->activeSiteId();

            if ($active === null) {
                return new Collection;
            }

            $holdsActiveSite = $global || (clone $assignments)->where('site_id', $active)->exists();

            return $holdsActiveSite && Site::query()->whereKey($active)->exists()
                ? new Collection([$active])
                : new Collection;
        }

        $siteIds = $global
            ? Site::query()->pluck('id')
            : (clone $assignments)->whereNotNull('site_id')->distinct()->pluck('site_id');

        return $siteIds->map(static fn (mixed $id): int => (int) $id)->unique()->values();
    }

    #[Override]
    public function assign(Authenticatable $user, mixed $role): void
    {
        $this->store($user, $role, $this->activeSiteId());
    }

    #[Override]
    public function assignGlobally(Authenticatable $user, mixed $role): void
    {
        $this->store($user, $role, null);
    }

    #[Override]
    public function assignOnSite(Authenticatable $user, Site $site, mixed $role): void
    {
        $this->store($user, $role, (int) $site->getKey());
    }

    /** Whether the person holds any Capell role, on any site, or has the developer tools. */
    public function usesCapell(Authenticatable $user): bool
    {
        if (DeveloperTools::switchedOnFor($user)) {
            return true;
        }

        return $this->assignments($user)?->exists() === true;
    }

    /** Whether one of the person's roles was given on every site, so they may see all sites at once. */
    public function worksOnEverySite(Authenticatable $user): bool
    {
        return $this->assignments($user)?->whereNull('site_id')->exists() === true;
    }

    /** Takes the template away on one site, or with no site, the every-site assignment. */
    public function revoke(Authenticatable $user, RoleTemplate $template, ?Site $site = null): void
    {
        $this->assignments($user)
            ?->where('template', $template->value)
            ->when(
                $site instanceof Site,
                static fn (Builder $query): Builder => $query->where('site_id', $site?->getKey()),
                static fn (Builder $query): Builder => $query->whereNull('site_id'),
            )
            ->delete();
    }

    private function store(Authenticatable $user, mixed $role, ?int $siteId): void
    {
        $identity = $this->identity($user);
        $name = $this->roleName($role);
        $template = $name === null ? null : RoleTemplate::tryFrom($name);

        throw_if($identity === null, InvalidArgumentException::class, 'Only saved user records can be given a Capell role.');
        throw_if(! $template instanceof RoleTemplate, InvalidArgumentException::class, sprintf('[%s] is not a Capell role. Use one of: %s.', $name ?? get_debug_type($role), implode(', ', array_column(RoleTemplate::cases(), 'value'))));

        // It may already be held under the name an earlier release stored people under.
        if ($this->assignments($user)?->where('template', $template->value)->where('site_id', $siteId)->exists() === true) {
            return;
        }

        RoleAssignment::query()->firstOrCreate([
            'assignable_type' => $identity[0],
            'assignable_id' => $identity[1],
            'template' => $template->value,
            'site_id' => $siteId,
        ]);
    }

    /**
     * Templates held on the active site plus those held on every site.
     *
     * @return list<RoleTemplate>
     */
    private function templatesInScope(?Authenticatable $user): array
    {
        $assignments = $this->assignments($user);

        if (! $assignments instanceof Builder) {
            return [];
        }

        $active = $this->activeSiteId();

        // Read the raw values: an unknown value left in the table is skipped, not a failure.
        $values = $assignments
            ->where(static function (Builder $query) use ($active): void {
                $query->whereNull('site_id');

                if ($active !== null) {
                    $query->orWhere('site_id', $active);
                }
            })
            ->toBase()
            ->distinct()
            ->pluck('template')
            ->all();

        $templates = [];

        foreach ($values as $value) {
            $template = $value instanceof RoleTemplate ? $value : RoleTemplate::tryFrom((string) $value);

            if ($template instanceof RoleTemplate && ! in_array($template, $templates, true)) {
                $templates[] = $template;
            }
        }

        return $templates;
    }

    /** The active site's id; a team id that is not a whole number names no Capell site. */
    private function activeSiteId(): ?int
    {
        $active = PermissionTeamContext::activeTeamId();

        if (is_int($active)) {
            return $active > 0 ? $active : null;
        }

        return is_string($active) && preg_match('/^[1-9]\d*$/D', $active) === 1 ? (int) $active : null;
    }

    /** @return Builder<RoleAssignment>|null */
    private function assignments(?Authenticatable $user): ?Builder
    {
        $identity = $this->identity($user);

        if ($identity === null || ! $user instanceof Model) {
            return null;
        }

        return RoleAssignment::query()
            ->whereIn('assignable_type', HostUserType::namesFor($user))
            ->where('assignable_id', $identity[1]);
    }

    /** @return array{0: string, 1: string}|null */
    private function identity(?Authenticatable $user): ?array
    {
        if (! $user instanceof Model || ! $user->exists) {
            return null;
        }

        $key = $user->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        return [$user->getMorphClass(), (string) $key];
    }

    private function roleName(mixed $role): ?string
    {
        if (is_string($role)) {
            return $role;
        }

        if (is_object($role) && isset($role->name) && is_string($role->name)) {
            return $role->name;
        }

        return null;
    }
}
