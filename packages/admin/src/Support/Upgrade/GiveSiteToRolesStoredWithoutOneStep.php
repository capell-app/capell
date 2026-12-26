<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Upgrade\AbstractUpgradeStep;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Override;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Earlier releases stored a role given for a site without that site, so the person saw no pages.
 *
 * It mends only what can mean one thing: one of the three default roles, held by somebody with no site at all,
 * where there is and only ever was one site. The role then opens that site and nothing more. Anybody else is left to the owner,
 * and Site health says so: people on an install that has or had several sites, roles an application made itself, and
 * people who have changed something here before, because an owner may have taken them off the site on purpose.
 */
final class GiveSiteToRolesStoredWithoutOneStep extends AbstractUpgradeStep
{
    public function id(): string
    {
        return 'capell-admin.site-for-roles-stored-without-one';
    }

    public function label(): string
    {
        return (string) __('capell-admin::message.upgrade_site_for_roles_label');
    }

    #[Override]
    public function package(): string
    {
        return 'capell-app/admin';
    }

    #[Override]
    public function shouldRun(UpgradeContext $context): bool
    {
        return $this->onlySite() instanceof Site && $this->peopleToMend() !== [];
    }

    public function run(UpgradeContext $context): bool
    {
        $site = $this->onlySite();
        $people = $site instanceof Site ? $this->peopleToMend() : [];

        if (! $site instanceof Site || $people === []) {
            return true;
        }

        $this->rolesWithoutSite()->whereIn('model_id', $people)->update([$this->siteColumn() => $site->getKey()]);
        $context->addNote(trans_choice('capell-admin::message.upgrade_site_for_roles_given', count($people), ['site' => $site->name]));

        return true;
    }

    /** The one site of an install that shares its roles between sites. A site in the bin counts as a second one. */
    private function onlySite(): ?Site
    {
        if (InstallMode::isEmbedded() || resolve(PermissionRegistrar::class)->teams
            || ! $this->userModel() instanceof Model || ! Schema::hasColumn($this->pivot(), $this->siteColumn())) {
            return null;
        }

        $sites = Site::query()->withTrashed()->limit(2)->get();
        $site = $sites->first();

        return $sites->count() === 1 && $site instanceof Site && ! $site->trashed() && ! $this->hadAnotherSite($site) ? $site : null;
    }

    /** A role could have been given for a site that has since been deleted for good. */
    private function hadAnotherSite(Site $site): bool
    {
        return $this->activity()
            ?->where('subject_type', $site->getMorphClass())
            ->where('subject_id', '!=', $site->getKey())
            ->exists() ?? false;
    }

    /** @return list<int|string> */
    private function peopleToMend(): array
    {
        $user = $this->userModel();

        if (! $user instanceof Model) {
            return [];
        }

        $people = $this->rolesWithoutSite()
            ->whereNotIn('model_id', $this->roleRows($user)->whereNotNull($this->siteColumn())->select('model_id'))
            ->whereNotIn('model_id', AccountWideRoles::holdersQuery($user, [UserListState::superAdminRoleName()]) ?? [])
            ->distinct()
            ->pluck('model_id')
            ->all();

        return array_values(array_diff($people, $this->whoHaveWorkedHere($user, $people)));
    }

    /**
     * @param  array<array-key, mixed>  $people
     * @return array<array-key, mixed>
     */
    private function whoHaveWorkedHere(Model $user, array $people): array
    {
        // Their own account changes whenever they sign in, so it says nothing about work on the site.
        return $this->activity()
            ?->where('causer_type', $user->getMorphClass())
            ->whereIn('causer_id', $people)
            ->where('subject_type', '!=', $user->getMorphClass())
            ->distinct()
            ->pluck('causer_id')
            ->all() ?? [];
    }

    /** @return EloquentBuilder<covariant Model>|null Null where the application keeps no activity log. */
    private function activity(): ?EloquentBuilder
    {
        $model = ActivityLogCompat::activityModelClass();
        $instance = new $model;

        return Schema::connection($instance->getConnectionName())->hasTable($instance->getTable()) ? $model::query() : null;
    }

    private function rolesWithoutSite(): Builder
    {
        $defaults = array_map(static fn (RolePreset $preset): string => $preset->roleName(), RolePreset::cases());

        return $this->roleRows($this->userModel())
            ->whereNull($this->siteColumn())
            ->whereIn('role_id', Role::query()->whereIn('name', $defaults)->whereNull($this->siteColumn())->pluck('id')->all());
    }

    private function roleRows(?Model $user): Builder
    {
        return DB::table($this->pivot())->where('model_type', $user?->getMorphClass());
    }

    private function userModel(): ?Model
    {
        $userModel = config('auth.providers.users.model');

        return is_string($userModel) && is_a($userModel, Model::class, true) ? new $userModel : null;
    }

    private function pivot(): string
    {
        return (string) config('permission.table_names.model_has_roles', 'model_has_roles');
    }

    private function siteColumn(): string
    {
        return (string) config('permission.column_names.team_foreign_key', 'team_id');
    }
}
