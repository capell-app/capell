<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\PermissionRegistrar;

final class PermissionTeamContext
{
    /** The site whose permissions apply right now; null outside any site. */
    public static function activeTeamId(): int|string|null
    {
        $teamId = resolve(PermissionRegistrar::class)->getPermissionsTeamId();

        return is_int($teamId) || is_string($teamId) ? $teamId : null;
    }

    /**
     * Loaded Eloquent relations are independent of Spatie's permission cache.
     * Refresh at entry for every authorisation computation. Relations loaded in
     * another team must be cleared on exit, including exceptional exits. When
     * the team is unchanged, relations loaded inside the operation stay on the
     * actor after either normal or exceptional exit.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public static function run(int|string|null $teamId, Closure $operation, ?Model $actor = null): mixed
    {
        $registrar = resolve(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $actor?->unsetRelation('roles')->unsetRelation('permissions');
        $registrar->setPermissionsTeamId($teamId);

        try {
            return $operation();
        } finally {
            $registrar->setPermissionsTeamId($previous);
            if ($previous !== $teamId) {
                $actor?->unsetRelation('roles')->unsetRelation('permissions');
            }
        }
    }
}
