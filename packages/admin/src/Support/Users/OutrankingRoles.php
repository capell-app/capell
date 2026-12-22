<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Shield\RolePermissionCeiling;
use Capell\Core\Contracts\Permissions\ListsSiteRoles;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;

/**
 * Which of a person's roles allow more than the signed-in person's own, in words, so a
 * greyed-out Edit button says why. The user policy decides; this only explains it.
 */
final class OutrankingRoles
{
    use ResolvesShieldPermission;

    /**
     * For an account the policy has refused. Null for someone who may not change people at all:
     * Filament then hides Edit, and greys it out with the reason for everyone else.
     */
    public static function notice(?Authenticatable $actor, Model $person): ?string
    {
        if (! $actor instanceof Authenticatable || ! resolve(UserAccess::class)->hasPermission($actor, self::permission('update', 'User'))) {
            return null;
        }

        $names = self::namesFor($actor, $person);

        return $names === [] ? (string) __('capell-admin::users_list.account_not_yours_to_change') : (string) __('capell-admin::users_list.role_beyond_yours', [
            'roles' => implode(', ', array_map(RoleLabel::label(...), $names)),
        ]);
    }

    /** @return list<string> */
    public static function namesFor(?Authenticatable $actor, Model $person): array
    {
        if (! $actor instanceof User || InstallMode::isEmbedded()) {
            return [];
        }

        return AccountQuestionMemo::remember('outranking roles', [$actor, $person], [], static fn (): array => self::readNames($actor, $person));
    }

    /** @return list<string> */
    private static function readNames(User $actor, Model $person): array
    {
        $access = resolve(UserAccess::class);

        // An application's own UserAccess may not list roles; the policy still decides without the names.
        if (! $person instanceof Authenticatable || ! $access instanceof ListsSiteRoles) {
            return [];
        }

        $ceiling = resolve(RolePermissionCeiling::class);
        $names = [];

        // Only the sites both work on: a role on any other site is not the signed-in person's to know about.
        foreach (SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)->get() as $site) {
            foreach ($access->rolesOnSite($person, $site)->loadMissing('permissions') as $role) {
                if ($ceiling->exceeding($actor, $role->permissions->pluck('name'), $site->getKey()) !== []) {
                    $names[] = (string) $role->getAttribute('name');
                }
            }
        }

        return array_values(array_unique($names));
    }
}
