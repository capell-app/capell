<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Admin\Actions\ResolveRoleDefaultPermissionsAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;

/**
 * What the enabled extensions, and the application's configuration, give Author, Editor and Administrator in an embedded install. A standalone install
 * writes the same defaults to its role records when an extension is added; here they are read from what each
 * extension declares, and the application's own role tables are never touched.
 *
 * Bound per request: the declarations are read once, and an extension switched off counts for nothing at once.
 */
final class EmbeddedExtensionPermissions
{
    /** @var array<string, list<string>>|null role => permissions */
    private ?array $byRole = null;

    /** @return list<string> */
    public function for(RoleTemplate $template): array
    {
        return ($this->byRole ??= $this->read())[$template->value] ?? [];
    }

    /** @return array<string, list<string>> */
    private function read(): array
    {
        $byRole = [];
        $owners = [];

        foreach (ResolveRoleDefaultPermissionsAction::run(ResolveDeclaredPermissionsAction::run(), logRefused: false) as $extension => $set) {
            foreach ($set->permissions as $permission) {
                // A permission belongs to the extension that declared it first; no other may give it to a role.
                $owners[$permission->key] ??= $extension;

                if ($owners[$permission->key] !== $extension) {
                    continue;
                }

                foreach ($this->rolesNamed($permission->defaultRoles) as $role) {
                    $byRole[$role][] = $permission->key;
                }
            }
        }

        foreach (RolePreset::cases() as $preset) {
            foreach ($this->configuredFor($preset) as $permission) {
                foreach ($this->rolesNamed([$preset->value]) as $role) {
                    $byRole[$role][] = $permission;
                }
            }
        }

        return $byRole;
    }

    /**
     * What the application's developer adds for the role. Signing in as somebody else stays the application's own.
     *
     * @return list<string>
     */
    private function configuredFor(RolePreset $role): array
    {
        $permissions = config('capell-admin.embedded.role_permissions.' . $role->value, []);

        return is_array($permissions)
            ? array_values(array_filter($permissions, static fn (mixed $name): bool => is_string($name) && $name !== '' && $name !== EmbeddedUserAccess::ACT_AS_SOMEBODY_ELSE))
            : [];
    }

    /**
     * The default roles these names stand for. An Administrator can do everything an Author or Editor can.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function rolesNamed(array $names): array
    {
        $roles = array_values(array_filter(array_map(RolePreset::forDeclaredName(...), $names)));

        return $roles === [] ? [] : array_values(array_unique([
            RolePreset::Administrator->value,
            ...array_map(static fn (RolePreset $role): string => $role->value, $roles),
        ]));
    }
}
