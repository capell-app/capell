<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Shield;

use Capell\Admin\Exceptions\ProtectedAccountException;
use Capell\Admin\Support\Impersonation\ImpersonationCeiling;
use Capell\Admin\Support\Users\RoleLabel;
use Illuminate\Contracts\Auth\Authenticatable;
use Spatie\Permission\Models\Role;

/**
 * The most a role editor may put on a role: only permissions the editor holds
 * in the role's own team. Without it, anyone allowed to edit roles could grant
 * themselves, or an account they control, authority they were never given.
 */
final readonly class RolePermissionCeiling
{
    public function __construct(private ImpersonationCeiling $held) {}

    /** Model-level backstop for a signed-in delete, whichever screen or action it came from. */
    public static function guardRoleDeleting(Role $role): void
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || resolve(self::class)->covers($actor, $role)) {
            return;
        }

        throw new ProtectedAccountException((string) __('capell-admin::generic.role_delete_beyond_your_own', ['roles' => RoleLabel::label($role->name)]));
    }

    /** Whether the actor holds everything this role allows, and so may change or delete it. */
    public function covers(?Authenticatable $actor, Role $role): bool
    {
        return $this->exceeding(
            $actor,
            $role->permissions()->pluck('name'),
            $role->getAttribute((string) config('permission.column_names.team_foreign_key', 'team_id')),
        ) === [];
    }

    /**
     * @param  iterable<mixed>  $requested
     * @return list<string> The requested permission names the actor does not hold.
     */
    public function exceeding(?Authenticatable $actor, iterable $requested, int|string|null $teamId): array
    {
        if (! $actor instanceof Authenticatable) {
            return array_values(array_filter(
                collect($requested)->filter(is_string(...))->unique()->all(),
            ));
        }

        $held = $this->held->heldPermissionNames($actor, $teamId === null ? null : (int) $teamId);

        if ($held === null) {
            return [];
        }

        return array_values(collect($requested)
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '' && ! isset($held[$name]))
            ->unique()
            ->all());
    }
}
