<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Role;

/**
 * Admits one deliberately created user to the admin panel by giving them Shield's panel user
 * role. Shield's own assign-on-create hook is off by default because it admits every user
 * created in a web request; invitations, the installer and the Users resource call this
 * instead, so only people an administrator chose are admitted.
 */
final class GrantPanelAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * From 4.4 on, Shield lets a person in only by a role of the panel's own guard, so that guard is used wherever the
     * person can hold it. The guard given here counts for a person who cannot.
     *
     * @return bool Whether the person was given the sign-in role now, and did not hold it before.
     */
    public function handle(Model $user, ?string $guard = null): bool
    {
        // An embedded install leaves panel access to the host and never writes its roles table.
        if (InstallMode::isEmbedded()) {
            return false;
        }

        $access = resolve(UserAccess::class);

        if (! $user instanceof Authenticatable || ! $access->managesRoles($user)) {
            return false;
        }

        $roleName = Utils::getPanelUserRoleName();

        // The panel user role is global, even when site roles are team scoped.
        return PermissionTeamContext::run(null, function () use ($access, $user, $roleName, $guard): bool {
            $role = Role::findOrCreate($roleName, $this->panelGuardFor($user) ?? $guard ?? (string) config('auth.defaults.guard', 'web'));

            throw_unless($role instanceof Role, RuntimeException::class, 'The sign-in role must be stored as a role record.');

            if ($access->holdsAnyRole($user, $role)) {
                return false;
            }

            $access->assign($user, $role);

            return true;
        }, $user);
    }

    private function panelGuardFor(Model $user): ?string
    {
        $guard = Filament::getPanel(AdminPanelEntrypoint::panel(), isStrict: false)?->getAuthGuard();

        return $guard !== null && Guard::getNames($user)->contains($guard) ? $guard : null;
    }
}
