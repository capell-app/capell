<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Models\Role;

/**
 * The "which sites can this person work on, and as what" fields, shared by the
 * Create user form and the Give site access action so both offer the same
 * choices under the same rules as the Manage site permissions form.
 */
final class SiteAccessFields
{
    /**
     * Sites the signed-in person may give access to: those they can manage permissions on.
     *
     * @return array<int, string>
     */
    public static function siteOptions(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        return SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)
            ->orderBy('name')
            ->get()
            ->filter(fn (Site $site): bool => $actor->can('managePermissions', $site))
            ->mapWithKeys(fn (Site $site): array => [(int) $site->getKey() => (string) $site->name])
            ->all();
    }

    /**
     * The roles the signed-in person may give on a site: none that allows more than their own there.
     *
     * @return array<int, string> role id => label and description
     */
    public static function roleOptions(int|string|null $siteId): array
    {
        $actor = auth()->user();
        $site = $actor instanceof User ? SiteAccess::forActor($actor, acrossAssignedSites: true)->site($siteId, fallbackToDefault: false) : null;

        if (! $actor instanceof User || ! $site instanceof Site) {
            return [];
        }

        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $superAdmin = (string) config('filament-shield.super_admin.name', 'super_admin');

        $roles = Role::query()
            ->where('name', '!=', $superAdmin)
            ->where('guard_name', 'web')
            ->where(fn ($query) => $query->whereNull($team)->orWhere($team, $site->getKey()))
            ->orderBy('name')
            ->get();

        return resolve(RoleGrantGuard::class)->grantableOnSite($actor, $site, $roles)
            ->mapWithKeys(fn (Role $role): array => [(int) $role->getKey() => RoleLabel::option($role->name)])
            ->all();
    }

    public static function repeater(string $name = 'site_access'): Repeater
    {
        return Repeater::make($name)
            ->label(__('capell-admin::site_permissions.assignments'))
            ->addActionLabel(__('capell-admin::site_permissions.add_site'))
            ->columns()
            ->defaultItems(0)
            ->dehydrated(false)
            ->schema([
                Select::make('site_id')
                    ->label(__('capell-admin::form.site'))
                    ->options(fn (): array => self::siteOptions())
                    ->live()
                    ->required()
                    ->distinct(),
                Select::make('role_ids')
                    ->label(__('capell-admin::form.site_permissions_roles'))
                    ->options(fn (Get $get): array => self::roleOptions($get('site_id')))
                    ->helperText(__('capell-admin::site_permissions.site_roles_help'))
                    ->multiple()
                    ->required(),
            ]);
    }
}
