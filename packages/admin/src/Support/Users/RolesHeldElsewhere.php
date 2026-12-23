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
 * Super admin and the sign-in role are never among the account-wide ones.
 */
final readonly class RolesHeldElsewhere
{
    /**
     * @param  array<int, string>  $accountWide  role id => name; empty where roles are kept per site, as they add nothing there
     * @param  array<int, string>  $onGoneSites  role id => name
     */
    private function __construct(
        private Model $person,
        private ?Authenticatable $viewer,
        public array $accountWide,
        public array $onGoneSites,
    ) {}

    /** @param  Authenticatable|null  $viewer  Only someone who sees every site can tell which sites are gone. */
    public static function by(Model $person, ?Authenticatable $viewer): self
    {
        $accountWide = resolve(PermissionRegistrar::class)->teams ? [] : self::named(AccountWideRoles::idsForUser($person));
        $content = AccountWideRoles::namesForUser($person);
        $onGoneSites = SiteAccess::forActor($viewer, acrossAssignedSites: true)->isGlobal()
            ? self::named(self::goneSiteRows($person, $viewer)->pluck('role_id')->all())
            : [];

        return new self($person, $viewer, array_filter($accountWide, static fn (string $name): bool => in_array($name, $content, true)), $onGoneSites);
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
            self::goneSiteRows($this->person, $this->viewer)->delete();
        }

        AccountWideRoles::sync($this->person, array_values(array_diff(AccountWideRoles::idsForUser($this->person), array_keys($this->accountWide))));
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

    private static function goneSiteRows(Model $person, ?Authenticatable $viewer): Builder
    {
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$person::class, $person->getMorphClass()])))
            ->where('model_id', $person->getKey())
            ->whereNotNull($team)
            ->whereNotIn($team, SiteAccess::forActor($viewer, acrossAssignedSites: true)->query(Site::class)->select('id')->toBase());
    }
}
