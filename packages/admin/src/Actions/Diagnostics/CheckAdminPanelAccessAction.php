<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Diagnostics;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\PanelAdmission;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\HostUserType;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class CheckAdminPanelAccessAction
{
    use AsFake;
    use AsObject;

    public function handle(): DoctorCheckResultData
    {
        $userModel = config('auth.providers.users.model');
        $guard = (string) config('auth.defaults.guard', 'web');
        $roleModel = config('permission.models.role');
        $roleName = (string) config('filament-shield.super_admin.name', config('capell.roles.super_admin', 'super_admin'));
        $panelId = AdminPanelEntrypoint::panel();
        $baseEvidence = [
            'user_model' => is_string($userModel) ? $userModel : null,
            'role_model' => is_string($roleModel) ? $roleModel : null,
            'guard' => $guard,
            'panel_id' => $panelId,
            'role_name' => $roleName,
        ];

        if (! is_string($userModel) || ! is_a($userModel, Authenticatable::class, true)) {
            return $this->failed('The configured auth provider user model is invalid.', $baseEvidence);
        }

        $userPrototype = new $userModel;
        if (! Schema::hasTable($userPrototype->getTable())) {
            return $this->failed('The users table does not exist.', $baseEvidence);
        }

        $panelRegistered = true;
        try {
            $panel = Filament::getPanel($panelId);
        } catch (Throwable) {
            // Filament is not booted, so no panel can be registered.
            $panel = null;
        }

        if (! $panel instanceof Panel) {
            $panel = Panel::make()->id($panelId);
            $panelRegistered = false;
        }

        if (InstallMode::isEmbedded()) {
            return $this->embeddedAccess($userPrototype, $panel, [...$baseEvidence, 'panel_registered' => $panelRegistered]);
        }

        /** @var list<Model&Authenticatable> $users */
        $users = $userModel::query()->limit(250)->get()->all();
        $accessibleUsers = 0;
        foreach ($users as $user) {
            if (! $user instanceof FilamentUser) {
                continue;
            }

            try {
                if ($user->canAccessPanel($panel)) {
                    $accessibleUsers++;
                }
            } catch (Throwable) {
                // A broken role/guard/pivot configuration proves no access.
            }
        }

        $roleCount = 0;
        $assignmentCount = 0;
        try {
            $userMorphType = $userPrototype->getMorphClass();
        } catch (Throwable) {
            $userMorphType = $userModel;
        }

        if (is_string($roleModel) && is_a($roleModel, Model::class, true)) {
            $rolePrototype = new $roleModel;
            $roleTable = $rolePrototype->getTable();
            $pivotTable = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
            if (Schema::hasTable($roleTable)) {
                $roleIds = $roleModel::query()->where('name', $roleName)->where('guard_name', $guard)->pluck($rolePrototype->getKeyName());
                $roleCount = $roleIds->count();
                if (Schema::hasTable($pivotTable) && $roleIds->isNotEmpty()) {
                    $assignmentCount = DB::table($pivotTable)->whereIn('role_id', $roleIds)->where('model_type', $userMorphType)->count();
                }
            }
        }

        $evidence = [...$baseEvidence, 'user_count' => count($users), 'matching_role_count' => $roleCount, 'matching_assignment_count' => $assignmentCount, 'accessible_user_count' => $accessibleUsers, 'panel_registered' => $panelRegistered];
        if ($accessibleUsers === 0) {
            return $this->failed(match (true) {
                count($users) === 0 => 'No users exist.',
                $assignmentCount === 0 => 'Users exist but no role assignments were found.',
                default => 'No configured user can access the Filament admin panel.',
            }, $evidence);
        }

        return new DoctorCheckResultData('Admin user access', true, sprintf('%d configured user(s) have effective admin panel access.', $accessibleUsers), id: 'core.admin.access', severity: DoctorCheckSeverity::Critical, evidence: $evidence);
    }

    /**
     * Inside a host's panel, Capell's roles are in its own table and the host decides who opens the panel.
     * Only people given a Capell role are looked at, as the host may have any number of other accounts.
     *
     * @param  array<string, mixed>  $evidence
     */
    private function embeddedAccess(Model $userPrototype, Panel $panel, array $evidence): DoctorCheckResultData
    {
        $holders = RoleAssignment::query()
            ->whereIn('assignable_type', HostUserType::namesFor($userPrototype))
            ->distinct()
            ->limit(250)
            ->pluck('assignable_id')
            ->all();
        $users = $userPrototype->newQuery()->whereKey($holders)->get();
        $accessible = $users->filter(function (Model $user) use ($panel): bool {
            try {
                return PanelAdmission::admits($user, $panel);
            } catch (Throwable) {
                return false;
            }
        })->count();

        $evidence = [...$evidence, 'user_count' => $users->count(), 'matching_assignment_count' => count($holders), 'accessible_user_count' => $accessible];

        if ($users->isEmpty()) {
            return $this->failed('Nobody has been given a Capell role.', $evidence, 'Give an existing account the Administrator role: php artisan capell:install --panel=<panel id> --admin-email=<email>, or UserAccess::assignGlobally() on an installed site.');
        }

        if ($accessible === 0) {
            return $this->failed('Nobody with a Capell role can open the panel.', $evidence, $userPrototype instanceof FilamentUser
                ? 'Let those people in from canAccessPanel() on your User model.'
                : 'Outside a local machine Filament lets in only a User model that implements Filament\\Models\\Contracts\\FilamentUser. Add it, with a canAccessPanel() method that lets those people in.');
        }

        return new DoctorCheckResultData('Admin user access', true, sprintf('%d account(s) with a Capell role can open the panel.', $accessible), id: 'core.admin.access', severity: DoctorCheckSeverity::Critical, evidence: $evidence);
    }

    /** @param array<string, mixed> $evidence */
    private function failed(string $message, array $evidence, string $fix = 'Create a user with the configured guard and grant effective access to the Filament admin panel.'): DoctorCheckResultData
    {
        return new DoctorCheckResultData('Admin user access', false, $message, $fix, id: 'core.admin.access', severity: DoctorCheckSeverity::Critical, evidence: $evidence);
    }
}
