<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * A site can already have Author, Editor or Administrator before the upgrade that introduces them
 * has run. Such a role is removed here while it is exactly as Capell created it and nobody uses it,
 * so the migrations after this one move the site's own roles, and the upgrade creates what is missing.
 *
 * A role that somebody holds, that a page is restricted to, or that was edited is left alone. An Author
 * role in use is marked for 2026_11_14_000002, because it never could publish. A site whose roles were
 * moved already is not changed.
 */
return new class extends Migration
{
    use ResolvesShieldPermission;

    /** 2026_11_14_000002 looks for this in `updated_at` and puts the real time back. */
    private const string NEW_AUTHOR_MARK = '2000-01-01 00:00:00';

    /**
     * The release that first made Author, Editor and Administrator together came out on 11 December 2026.
     * A role of one of those names that is older was on the site before, and stays whatever it holds.
     */
    private const string DEFAULT_ROLES_FIRST_MADE = '2026-12-10 00:00:00';

    public function up(): void
    {
        // Permission names come from the Filament Shield configuration; without Shield there are no admin roles.
        if (InstallMode::isEmbedded() || ! app()->bound('filament-shield')) {
            return;
        }

        $ran = resolve('migrator')->getRepository()->getRan();

        if (in_array('2026_12_10_000030_move_standalone_roles_to_the_three_default_roles', $ran, true)) {
            return;
        }

        $roles = $this->table('roles');

        foreach (['roles', 'permissions', 'role_has_permissions', 'model_has_roles'] as $table) {
            if (! Schema::hasTable($this->table($table))) {
                return;
            }
        }

        $publishIsGrantedLater = ! in_array('2026_11_14_000001_grant_publish_page_where_update_page_is_granted', $ran, true);

        DB::transaction(function () use ($roles, $publishIsGrantedLater): void {
            foreach (RolePreset::cases() as $preset) {
                foreach (DB::table($roles)->where('name', $preset->roleName())->where('guard_name', $this->guard())->get() as $role) {
                    if (! $this->isAsCreated($role, $preset)) {
                        continue;
                    }

                    if (! $this->isUsed((int) $role->id)) {
                        DB::table($this->table('role_has_permissions'))->where($this->roleKey(), $role->id)->delete();
                        DB::table($roles)->where('id', $role->id)->delete();
                    } elseif ($preset === RolePreset::Author && $publishIsGrantedLater) {
                        DB::table($roles)->where('id', $role->id)->update(['updated_at' => self::NEW_AUTHOR_MARK]);
                    }
                }
            }
        });

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The upgrade creates a missing default role again.
    }

    /** Whether the role holds the default list as Capell gave it: nothing added, and nothing it could have been given left out. */
    private function isAsCreated(stdClass $role, RolePreset $preset): bool
    {
        $createdAt = $role->created_at ?? null;

        if ($createdAt === null || $createdAt !== ($role->updated_at ?? null)) {
            return false;
        }

        // An older role is not one of the three made together, even when it holds the same list.
        if ((string) $createdAt < self::DEFAULT_ROLES_FIRST_MADE) {
            return false;
        }

        $permissions = $this->table('permissions');
        $pivot = $this->table('role_has_permissions');
        $permissionKey = (string) config('permission.column_names.permission_pivot_key', 'permission_id') ?: 'permission_id';
        $held = DB::table($permissions)
            ->join($pivot, $pivot . '.' . $permissionKey, '=', $permissions . '.id')
            ->where($pivot . '.' . $this->roleKey(), $role->id)
            ->pluck($permissions . '.name')
            ->all();

        if ($held === []) {
            return false;
        }

        // A permission made after the role, by a later step of an upgrade that stopped, was not there to be given.
        $older = DB::table($permissions)
            ->where('guard_name', $this->guard())
            ->where(static fn ($query) => $query->whereNull('created_at')->orWhere('created_at', '<', $createdAt))
            ->pluck('name')
            ->all();

        return array_any(
            $this->defaultLists($preset),
            static fn (array $list): bool => array_diff($held, $list) === [] && array_diff(array_intersect($list, $older), $held) === [],
        );
    }

    private function isUsed(int $roleId): bool
    {
        $restrictions = TableName::resolve('page_role_restrictions');

        return DB::table($this->table('model_has_roles'))->where($this->roleKey(), $roleId)->exists()
            || (Schema::hasTable($restrictions) && DB::table($restrictions)->where('role_id', $roleId)->exists());
    }

    /**
     * The lists Capell has created the role with, written out because a later release may change them.
     *
     * @return list<list<string>>
     */
    private function defaultLists(RolePreset $preset): array
    {
        $author = [
            ...$this->names('Page', ['view_any', 'view', 'create', 'update', 'edit_content', 'edit_layout']),
            ...$this->names('PageUrl', ['view_any', 'view', 'create', 'update']),
            ...$this->names('Media', ['view_any', 'view', 'create', 'update']),
        ];

        if ($preset === RolePreset::Author) {
            return [$author];
        }

        $editor = [...$author, CapellPermission::PublishPage->name(), CapellPermission::RollbackPage->name(), ...$this->names('Page', ['restore'])];
        $recentlyDeleted = $this->names('RecentlyDeletedPage', ['view']);

        if ($preset === RolePreset::Editor) {
            return [[...$editor, ...$recentlyDeleted], $editor];
        }

        $administrator = [
            ...$editor,
            ...$this->names('Page', ['delete']),
            ...$this->names('Media', ['delete']),
            ...$this->names('Navigation', ['view_any', 'view', 'create', 'update', 'delete', 'reorder']),
            ...$this->names('Site', ['view_any', 'view', 'update']),
            ...$this->names('User', ['view_any', 'view', 'create', 'update']),
            CapellPermission::UpdateOwnSite->name(),
            CapellPermission::ManageSitePermissions->name(),
            CapellPermission::ManagePageRestrictions->name(),
            ...$this->names('SitemapPage', ['view']),
            ...$this->names('SiteAdminMetricsPage', ['view']),
            ...$this->names('DashboardToolsPage', ['view']),
        ];

        return [
            [...$administrator, ...$recentlyDeleted, ...$this->names('Redirect', ['view_any', 'view', 'create', 'update', 'delete'])],
            [...$administrator, ...$recentlyDeleted, ...$this->names('PageUrl', ['delete'])],
            [...$administrator, ...$this->names('PageUrl', ['delete'])],
        ];
    }

    /**
     * @param  list<string>  $affixes
     * @return list<string>
     */
    private function names(string $subject, array $affixes): array
    {
        return array_map(static fn (string $affix): string => self::permission($affix, $subject), $affixes);
    }

    private function guard(): string
    {
        return (string) config('auth.defaults.guard', 'web');
    }

    private function table(string $name): string
    {
        return (string) config('permission.table_names.' . $name, $name);
    }

    private function roleKey(): string
    {
        return (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';
    }
};
