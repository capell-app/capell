<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static Collection<int, Model> run() */
final class ResolveDefaultPackageOperationRecipientsAction
{
    use AsFake;
    use AsObject;

    /** @return Collection<int, Model> */
    public function handle(): Collection
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return new Collection;
        }

        if (InstallMode::isEmbedded()) {
            return CapellPeople::owners();
        }

        $role = config('capell.roles.super_admin', 'super_admin');
        $model = new $userModel;
        $query = $model->newQuery()->orderBy($model->qualifyColumn($model->getKeyName()));

        if (
            is_string($role)
            && method_exists($model, 'roles')
            && method_exists($model, 'hasRole')
            && method_exists($model, 'scopeGlobalAdmins')
            && method_exists($model, 'isGlobalAdmin')
        ) {
            return $query->where(static function (Builder $query) use ($role): void {
                $query->getModel()->callNamedScope('globalAdmins', [$query]);

                if (! config('permission.teams')) {
                    $query->orWhereHas('roles', static fn (Builder $roleQuery): Builder => $roleQuery->where('name', $role));
                }
            })->get();
        }

        return $query->get()
            ->filter(fn (Model $user): bool => $this->isAdminRecipient($user))
            ->values();
    }

    /** Whether a user is one the default recipients would include; subscribers are held to the same rule. */
    public function canReceive(Model $user): bool
    {
        return $this->isAdminRecipient($user);
    }

    private function isAdminRecipient(Model $user): bool
    {
        return $user instanceof Authenticatable && resolve(UserAccess::class)->isGlobalAdministrator($user);
    }
}
