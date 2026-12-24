<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Capell\Admin\Policies\RolePolicy;
use Capell\Admin\Policies\UserPolicy;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Who may manage the people and roles of an application that has Capell in its own panel.
 *
 * A policy of the application's own always decides. Without one, Filament opens a screen to everybody
 * who may enter the panel. Earlier releases kept such screens to Capell's Administrators by giving the
 * models Capell's own policies, and an application that relied on that keeps it until it has a policy or
 * its configuration says it wants none. The installer writes that setting for a new install, so an
 * environment without it is one an earlier release was installed into.
 */
final class HostAccountPolicies
{
    public const string CONFIG_KEY = 'capell-admin.embedded.refuse_accounts_without_policy';

    /** Called once every provider has booted, so a policy the application registers itself is seen. */
    public static function register(): void
    {
        if (! self::refusesWithoutPolicy()) {
            return;
        }

        foreach (self::models() as $model => $policy) {
            if (Gate::getPolicyFor($model) === null) {
                Gate::policy($model, $policy);
            }
        }
    }

    /** Only a plain "false" opens the screens: a missing or mistyped setting keeps them closed. */
    public static function refusesWithoutPolicy(): bool
    {
        return config(self::CONFIG_KEY) !== false;
    }

    /**
     * On a host's own people and roles a Capell role counts for what its list names, and being Capell's owner
     * adds nothing: those accounts are the application's.
     */
    public static function allows(Authenticatable $person, string $permission): bool
    {
        $access = resolve(UserAccess::class);

        return InstallMode::isEmbedded()
            ? in_array($permission, $access->permissionNames($person) ?? [], true)
            : $access->hasPermission($person, $permission);
    }

    /** One sentence for the doctor and the upgrade, or null when every such screen has a policy behind it. */
    public static function notice(): ?string
    {
        $without = InstallMode::isEmbedded() ? array_values(array_filter(self::withoutPolicy(), self::hasScreen(...))) : [];

        if ($without === []) {
            return null;
        }

        $models = implode(' ' . __('capell-admin::message.host_accounts_or') . ' ', $without);

        return self::refusesWithoutPolicy()
            ? (string) __('capell-admin::message.host_accounts_refused', ['models' => $models])
            : (string) __('capell-admin::message.host_accounts_open', ['models' => $models]);
    }

    /** @return list<class-string<Model>> the models only Capell's policy, or none at all, answers for */
    public static function withoutPolicy(): array
    {
        return array_keys(array_filter(self::models(), static function (string $capellPolicy, string $model): bool {
            $policy = Gate::getPolicyFor($model);

            return $policy === null || $policy instanceof $capellPolicy;
        }, ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<class-string<Model>, class-string> */
    public static function models(): array
    {
        /** @var class-string<Model> $roleModel */
        $roleModel = ShieldUtils::getRoleModel();
        $policies = [$roleModel => RolePolicy::class];
        $userModel = self::userModel();

        if ($userModel !== null) {
            $policies[$userModel] = UserPolicy::class;
        }

        return $policies;
    }

    /** @param  class-string<Model>  $model */
    private static function hasScreen(string $model): bool
    {
        return array_any(
            Filament::getPanels(),
            static fn (Panel $panel): bool => array_any(
                $panel->getResources(),
                static fn (string $resource): bool => is_subclass_of($resource, Resource::class) && $resource::getModel() === $model,
            ),
        );
    }

    /** @return class-string<Model>|null */
    private static function userModel(): ?string
    {
        $userModel = config('auth.providers.users.model');

        return is_string($userModel) && is_a($userModel, Model::class, true) ? $userModel : null;
    }
}
