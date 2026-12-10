<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\GrantCapellDefaultRolePermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Shield\ResolveDefaultGlobalResourcePermissionsAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Filament\Resources\BlockTemplates\BlockTemplateResource;
use Capell\Admin\Tests\AdminTestCase;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    EnsureCapellPermissionsAction::run();
});

it('grants install defaults and invalidates cached permissions', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->cacheKey = 'capell-test-role-permissions';

    cache()->forever($registrar->cacheKey, ['stale']);

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Install);

    expect(cache()->has($registrar->cacheKey))->toBeFalse();

    $authorRole = Role::findByName('author');
    $editorRole = Role::findByName('editor');
    $adminRole = Role::findByName('administrator');
    $superRole = Role::findByName('super_admin');

    expect($adminRole->hasPermissionTo(CapellPermission::ManageSitePermissions->name(), 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ManagePageRestrictions->name(), 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ExportSite->name(), 'web'))->toBeFalse()
        ->and($superRole->hasPermissionTo(CapellPermission::ExportSite->name(), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(CapellPermission::RollbackPage->name(), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(ResourceEnum::PageUrl->permission('view_any'), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(ResourceEnum::PageUrl->permission('view'), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(ResourceEnum::PageUrl->permission('create'), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(ResourceEnum::PageUrl->permission('update'), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(CapellPermission::PublishPage->name(), 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(CapellPermission::ManageSitePermissions->name(), 'web'))->toBeFalse()
        ->and($authorRole->hasPermissionTo(ResourceEnum::PageUrl->permission('update'), 'web'))->toBeTrue()
        ->and($authorRole->hasPermissionTo(CapellPermission::PublishPage->name(), 'web'))->toBeFalse()
        ->and($adminRole->hasPermissionTo(CapellPermission::ImpersonateUsers->name(), 'web'))->toBeFalse();

    assertGlobalResourcesStayWithTheSuperAdmin($this);
});

/** Activity and block templates are shared by every site, so no default role holds them. */
function assertGlobalResourcesStayWithTheSuperAdmin(AdminTestCase $test): void
{
    foreach (['author', 'editor', 'administrator'] as $roleName) {
        $role = Role::findByName($roleName);

        foreach ([ResourceEnum::Activity, ResourceEnum::BlockTemplate] as $resource) {
            foreach (['view_any', 'view'] as $affix) {
                expect($role->checkPermissionTo($resource->permission($affix)))->toBeFalse();
            }
        }
    }

    $test->actingAsRole('administrator');
    expect(ActivityResource::canViewAny())->toBeFalse()
        ->and(BlockTemplateResource::canViewAny())->toBeFalse()
        ->and(BlockTemplateResource::canCreate())->toBeFalse();

    $test->actingAsRole('editor');
    expect(ActivityResource::canViewAny())->toBeFalse()
        ->and(BlockTemplateResource::canViewAny())->toBeFalse();
}

it('keeps global resources with the super admin when seeding roles', function (): void {
    AssignPermissionsToRole::run(resources: [ResourceEnum::Activity, ResourceEnum::BlockTemplate]);
    SeedDefaultRolesAction::run();

    assertGlobalResourcesStayWithTheSuperAdmin($this);

    $this->actingAsRole('super_admin');
    expect(ActivityResource::canViewAny())->toBeTrue()
        ->and(BlockTemplateResource::canViewAny())->toBeTrue()
        ->and(BlockTemplateResource::canCreate())->toBeTrue();
});

it('adds upgrade defaults and backfills editor URL abilities while preserving custom grants', function (): void {
    $customPermission = Permission::findOrCreate('custom.client.permission');
    $adminRole = Role::findOrCreate('administrator');
    $adminRole->givePermissionTo($customPermission);

    foreach (['view_any', 'view', 'create', 'update'] as $affix) {
        Permission::create(['name' => ResourceEnum::PageUrl->permission($affix), 'guard_name' => 'web']);
    }

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);

    $adminRole->refresh();
    $editorRole = Role::findByName('editor');

    expect($adminRole->hasPermissionTo('custom.client.permission', 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ManageSitePermissions->name(), 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ExportSite->name(), 'web'))->toBeFalse()
        ->and($editorRole->hasPermissionTo('ViewAny:PageUrl', 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo('View:PageUrl', 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo('Create:PageUrl', 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo('Update:PageUrl', 'web'))->toBeTrue()
        ->and($editorRole->hasPermissionTo(CapellPermission::RollbackPage->name(), 'web'))->toBeTrue()
        ->and(Role::findByName('author')->hasPermissionTo('Update:PageUrl', 'web'))->toBeTrue();

    assertGlobalResourcesStayWithTheSuperAdmin($this);
});

it('creates missing built-in roles when granting defaults', function (): void {
    Role::query()
        ->whereIn('name', ['author', 'editor', 'administrator', 'super_admin'])
        ->delete();

    expect(Role::query()->whereIn('name', ['author', 'editor', 'administrator', 'super_admin'])->exists())->toBeFalse();

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(Role::query()->where('name', 'author')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'editor')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'administrator')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'super_admin')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'admin')->exists())->toBeFalse();
});

it('grants upgrade defaults under the role guard independently of the panel guard and remains idempotent', function (bool $superAdminViaGate): void {
    config()->set('auth.guards.panel', config('auth.guards.web'));
    config()->set('auth.defaults.guard', 'web');
    config()->set('filament-shield.super_admin.define_via_gate', $superAdminViaGate);
    Filament::getDefaultPanel()->authGuard('panel');
    $admin = Role::findOrCreate('administrator', 'web');
    $custom = Permission::findOrCreate('custom.client.permission', 'web');
    $admin->givePermissionTo($custom);
    $otherGuardAdmin = Role::findOrCreate('administrator', 'panel');
    $otherGuardCustom = Permission::findOrCreate('custom.panel.permission', 'panel');
    $otherGuardAdmin->givePermissionTo($otherGuardCustom);
    $globalPermissions = ResolveDefaultGlobalResourcePermissionsAction::run();

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);

    // Global resources are shared by every site, so the Administrator is not given them.
    expect($globalPermissions)->toHaveCount(50)
        ->and($admin->refresh()->permissions()->pluck('name')->all())->toContain($custom->name)
        ->toContain(CapellPermission::ManageSitePermissions->name())
        ->and($admin->permissions()->whereIn('name', $globalPermissions)->count())->toBe(0)
        ->and(Role::findByName('editor', 'web')->permissions()->whereIn('name', $globalPermissions)->count())->toBe(0)
        ->and(Permission::query()->where('guard_name', 'panel')->whereIn('name', $globalPermissions)->count())->toBe(0)
        ->and($otherGuardAdmin->refresh()->permissions()->pluck('name')->all())->toBe([$otherGuardCustom->name]);

    $editor = Role::findByName('editor', 'web');
    foreach (['view_any', 'view', 'create', 'update'] as $affix) {
        expect($editor->hasPermissionTo(ResourceEnum::PageUrl->permission($affix), 'web'))->toBeTrue();
    }

    expect($editor->hasPermissionTo(CapellPermission::RollbackPage->name(), 'web'))->toBeTrue();

    $permissionCount = Permission::query()->count();
    $pivotCount = DB::table(config('permission.table_names.role_has_permissions'))->count();

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(Permission::query()->count())->toBe($permissionCount)
        ->and(DB::table(config('permission.table_names.role_has_permissions'))->count())->toBe($pivotCount)
        ->and($admin->refresh()->permissions()->pluck('name')->all())->toContain($custom->name);
})->with([
    'super admin via Gate' => true,
    'direct super admin grants' => false,
]);

it('gives an existing administrator role Dashboard tools on upgrade, once, and leaves editors without it', function (): void {
    $admin = Role::findOrCreate('administrator', 'web');
    $editor = Role::findOrCreate('editor', 'web');
    expect(Permission::query()->where('name', 'View:DashboardToolsPage')->exists())->toBeFalse();

    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);
    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($admin->fresh()?->hasPermissionTo('View:DashboardToolsPage', 'web'))->toBeTrue()
        ->and($editor->fresh()?->hasPermissionTo('View:DashboardToolsPage', 'web'))->toBeFalse()
        ->and(DB::table('role_has_permissions')
            ->where('role_id', $admin->getKey())
            ->where('permission_id', Permission::findByName('View:DashboardToolsPage', 'web')->getKey())
            ->count())->toBe(1);
});
