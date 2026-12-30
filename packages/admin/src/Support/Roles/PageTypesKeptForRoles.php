<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Roles;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\PageRoleRestriction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * A page type can be kept for the holders of chosen roles. A role that is the only one a page type is kept for stays
 * until the page type names another role, or none.
 */
final class PageTypesKeptForRoles
{
    /**
     * @param  iterable<array-key, mixed>  $roles
     * @return list<string> the names of the page types that are kept for these roles alone
     */
    public static function keptForOnly(iterable $roles): array
    {
        $leaving = [];

        foreach ($roles as $role) {
            if ($role instanceof Model) {
                $leaving[] = (int) $role->getKey();
            }
        }

        if ($leaving === []) {
            return [];
        }

        $rolesByType = [];

        foreach (PageRoleRestriction::query()->where('restrictable_type', (new Blueprint)->getMorphClass())->get(['restrictable_id', 'role_id']) as $rule) {
            $rolesByType[$rule->restrictable_id][] = $rule->role_id;
        }

        // A type that another role still holds stays closed, so its rule can lose this one.
        $kept = array_keys(array_filter(
            $rolesByType,
            static fn (array $roleIds): bool => array_diff($roleIds, $leaving) === [],
        ));

        if ($kept === []) {
            return [];
        }

        // A page type in the bin comes back with its rule.
        return array_values(Blueprint::query()->withTrashed()->whereKey($kept)->orderBy('name')->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all());
    }

    /**
     * Keeps the roles while a page type needs one of them, and says which type.
     *
     * @param  iterable<array-key, mixed>  $roles
     */
    public static function refuseDeleting(Action $action, iterable $roles): void
    {
        $types = self::keptForOnly($roles);

        if ($types === []) {
            return;
        }

        Notification::make('role_keeps_page_types')
            ->title(__('capell-admin::generic.role_delete_keeps_page_types', ['types' => implode(', ', array_map(e(...), $types))]))
            ->warning()
            ->send();

        $action->cancel();
    }
}
