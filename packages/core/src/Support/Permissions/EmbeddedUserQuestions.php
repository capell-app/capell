<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use BackedEnum;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Extensions ask the signed-in person's model what it may do, by calling methods
 * such as checkPermissionTo() on it. A host's own User model has none of them, so one installed extension would stop every page of the host's
 * panel, its dashboard included. In an embedded install these questions are
 * answered from Capell's own role assignments instead.
 *
 * A method the host's model has itself is never replaced: PHP finds it first, and
 * a query scope of the same name is still called. Only questions are answered;
 * nothing here gives or takes away a role.
 */
final class EmbeddedUserQuestions
{
    public static function register(): void
    {
        foreach (self::answers() as $method => $answer) {
            if (Builder::hasGlobalMacro($method)) {
                continue;
            }

            Builder::macro($method, function (mixed ...$arguments) use ($method, $answer): mixed {
                /** @var Builder<Model> $this */
                $model = $this->getModel();

                if ($model->hasNamedScope($method)) {
                    return $this->callNamedScope($method, $arguments);
                }

                return InstallMode::isEmbedded() && $model instanceof Authenticatable && $model->exists
                    ? $answer(resolve(UserAccess::class), $model, ...$arguments)
                    : $this->getQuery()->{$method}(...$arguments);
            });
        }
    }

    /** @return array<string, Closure> */
    private static function answers(): array
    {
        $holds = static fn (UserAccess $access, Authenticatable $user, mixed $permission): bool => $access->hasPermission($user, self::name($permission));
        $holdsAny = static fn (UserAccess $access, Authenticatable $user, mixed ...$permissions): bool => array_any(
            Arr::flatten($permissions),
            static fn (mixed $permission): bool => $access->hasPermission($user, self::name($permission)),
        );
        $hasRole = static fn (UserAccess $access, Authenticatable $user, mixed $roles): bool => $access->holdsAnyRole(
            $user,
            array_values(array_map(self::name(...), Arr::flatten([$roles]))),
        );

        return [
            'checkPermissionTo' => $holds,
            'hasPermissionTo' => $holds,
            'hasAnyPermission' => $holdsAny,
            'hasPermissionForSite' => static fn (UserAccess $access, Authenticatable $user, Site $site, string $permission): bool => PermissionTeamContext::run(
                $site->getKey(),
                static fn (): bool => $access->hasPermission($user, $permission),
            ),
            'hasRole' => $hasRole,
            'hasAnyRole' => $hasRole,
            'isGlobalAdmin' => static fn (UserAccess $access, Authenticatable $user): bool => $access->isGlobalAdministrator($user),
            'getAssignedSiteIds' => static fn (UserAccess $access, Authenticatable $user): mixed => $access->assignedSiteIds($user),
            'getAllAssignedSiteIds' => static fn (UserAccess $access, Authenticatable $user): mixed => $access->assignedSiteIds($user, acrossAllSites: true),
        ];
    }

    private static function name(mixed $named): string
    {
        return match (true) {
            is_string($named) => $named,
            $named instanceof BackedEnum => (string) $named->value,
            is_object($named) && isset($named->name) && is_string($named->name) => $named->name,
            default => '',
        };
    }
}
