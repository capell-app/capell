<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles a person holds that no site in their list shows: for the whole account, or on a site
 * that is in the bin or deleted for good. Where every site shares its roles they still count on
 * each site the person works on, so a change to "all sites" takes them away as well.
 * Super admin and the sign-in role are never among the account-wide ones, and roles of the
 * application's own are kept: see RolesOutsideCapell.
 */
final readonly class RolesHeldElsewhere
{
    /**
     * @param  array<int, string>  $accountWide  role id => name; where roles are kept per site only those a page type is kept for, as the others add nothing there
     * @param  array<int, string>  $onGoneSites  role id => name
     * @param  array<int, string>  $outsideCapell  role id => name of the application's own roles, wherever the person holds them
     */
    private function __construct(
        private Model $person,
        private ?Authenticatable $viewer,
        public array $accountWide,
        public array $onGoneSites,
        public array $outsideCapell,
    ) {}

    /** @param  Authenticatable|null  $viewer  Only someone who sees every site can tell which sites are gone. */
    public static function by(Model $person, ?Authenticatable $viewer): self
    {
        $outside = RolesOutsideCapell::heldBy($person);
        $accountWideIds = AccountWideRoles::idsForUser($person);
        $accountWide = self::named(resolve(PermissionRegistrar::class)->teams ? RolesOutsideCapell::keptForPageTypes($accountWideIds) : $accountWideIds);
        $content = AccountWideRoles::namesForUser($person);
        $onGoneSites = SiteAccess::forActor($viewer, acrossAssignedSites: true)->isGlobal()
            ? self::named(self::goneSiteRows($person, $viewer, array_keys($outside))->pluck('role_id')->all())
            : [];

        return new self(
            $person,
            $viewer,
            array_diff_key(array_filter($accountWide, static fn (string $name): bool => in_array($name, $content, true)), $outside),
            $onGoneSites,
            $outside,
        );
    }

    public function none(): bool
    {
        return $this->accountWide === [] && $this->onGoneSites === [];
    }

    /** @return list<string> role names that say something about what the person does */
    public function names(): array
    {
        return array_values(array_unique(array_filter([...$this->accountWide, ...$this->onGoneSites], static fn (string $name): bool => ! HiddenRoles::isHidden($name))));
    }

    public function takeAway(): void
    {
        // Found only for someone who sees every site: to anyone else, a site they do not work on would look gone.
        if ($this->onGoneSites !== []) {
            self::goneSiteRows($this->person, $this->viewer, array_keys($this->outsideCapell))->delete();
        }

        AccountWideRoles::sync($this->person, array_values(array_diff(AccountWideRoles::idsForUser($this->person), array_keys($this->accountWide))));
    }

    /**
     * Where every site shares its roles, a role of the application's own counts wherever it is stored, so one that was
     * held on a site is held for the whole account from now on. It opens no site that way.
     */
    public function keepRolesOutsideCapell(): void
    {
        if ($this->outsideCapell !== [] && ! resolve(PermissionRegistrar::class)->teams) {
            AccountWideRoles::sync($this->person, array_values(array_unique([...AccountWideRoles::idsForUser($this->person), ...array_keys($this->outsideCapell)])));
        }
    }

    /**
     * @param  array<mixed>  $roleIds
     * @return array<int, string>
     */
    private static function named(array $roleIds): array
    {
        /** @var array<int, string> $names */
        $names = $roleIds === [] ? [] : Role::query()->whereKey(array_unique($roleIds))->orderBy('name')->pluck('name', 'id')->all();

        return $names;
    }

    /** @param  list<int>  $outsideCapell  left alone under a number that is no site of Capell's, as the application may mean something else by it */
    private static function goneSiteRows(Model $person, ?Authenticatable $viewer, array $outsideCapell): Builder
    {
        $sites = SiteAccess::forActor($viewer, acrossAssignedSites: true)->query(Site::class);
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$person::class, $person->getMorphClass()])))
            ->where('model_id', $person->getKey())
            ->whereNotNull($team)
            ->whereNotIn($team, $sites->clone()->select('id')->toBase())
            ->when($outsideCapell !== [], static fn (Builder $rows): Builder => $rows->where(static fn (Builder $row): Builder => $row
                ->whereNotIn('role_id', $outsideCapell)
                ->orWhereIn($team, $sites->clone()->onlyTrashed()->select('id')->toBase())));
    }
}
