<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Support\Users\UserListState;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('links roles to the permission editing form from a row action', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');

    Livewire::test(ListRoles::class)
        ->assertSuccessful()
        ->assertTableActionVisible('updatePermissions', record: $role)
        ->assertTableActionHasUrl('updatePermissions', RoleResource::getUrl('edit', ['record' => $role]), record: $role);
});

it('uses clearer copy for the built-in select all permissions toggle', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.role_select_all_permissions'));
});

it('uses Capell empty state copy for missing roles', function (): void {
    Role::query()->delete();
    Permission::findOrCreate('view_any_role');
    test()->actingAs(test()->createUserWithPermission('view_any_role'));

    Livewire::test(ListRoles::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.no_roles'));
});

it('hides the update permissions action from users who cannot update roles', function (): void {
    Permission::findOrCreate('view_any_role');
    $role = Role::findOrCreate('content_manager', 'web');

    test()->actingAs(test()->createUserWithPermission('view_any_role'));

    Livewire::test(ListRoles::class)
        ->assertSuccessful()
        ->assertTableActionHidden('updatePermissions', record: $role);
});

it('counts the people holding each role and links a row click to the permissions form', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');
    $role->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
    test()->createUserWithRole('content_manager');
    test()->createUserWithRole('content_manager');

    Livewire::test(ListRoles::class)
        ->assertSuccessful()
        ->assertTableColumnStateSet('users_count', 2, record: $role)
        ->assertSee('3 days ago');

    $table = Livewire::test(ListRoles::class)->instance()->getTable();

    expect($table->getRecordUrl($role))->toBe(RoleResource::getUrl('edit', ['record' => $role]));
});

it('keeps the built-in roles out of the delete action and bulk delete', function (): void {
    $system = Role::findOrCreate(UserListState::editorRoleName(), 'web');
    $custom = Role::findOrCreate('content_manager', 'web');

    Livewire::test(ListRoles::class)
        ->assertTableActionHidden('delete', record: $system)
        ->assertTableActionVisible('delete', record: $custom)
        ->selectTableRecords([$system->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified(__('capell-admin::generic.role_system_not_deletable'));

    expect(Role::query()->whereKey($system->getKey())->exists())->toBeTrue();
});

it('keeps a role while pages of a type can only be opened with it, and lets it go once another role opens them too', function (): void {
    $only = Role::findOrCreate('legal_team', 'web');
    $second = Role::findOrCreate('content_manager', 'web');
    $type = Blueprint::factory()->page()->createOne();
    $type->syncRoleRestrictions([$only->getKey()]);

    Livewire::test(ListRoles::class)
        ->callAction(TestAction::make('delete')->table($only));

    Livewire::test(ListRoles::class)
        ->selectTableRecords([$only->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(Role::query()->whereKey($only->getKey())->exists())->toBeTrue()
        ->and($type->refresh()->isRoleRestricted())->toBeTrue();

    $type->syncRoleRestrictions([$only->getKey(), $second->getKey()]);

    Livewire::test(ListRoles::class)
        ->callAction(TestAction::make('delete')->table($only));

    expect(Role::query()->whereKey($only->getKey())->exists())->toBeFalse()
        ->and($type->refresh()->isRoleRestricted())->toBeTrue();
});

it('gives no row link to someone who cannot update roles, so a click never ends in a 403', function (): void {
    Permission::findOrCreate('view_any_role');
    $role = Role::findOrCreate('content_manager', 'web');

    test()->actingAs(test()->createUserWithPermission('view_any_role'));

    $table = Livewire::test(ListRoles::class)->assertSuccessful()->instance()->getTable();

    expect($table->getRecordUrl($role))->toBeNull();
});

it('counts only the people a site operator may see on each role', function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;

    try {
        $site = Site::factory()->createOne();
        $foreignSite = Site::factory()->createOne();
        $shared = Role::query()->create(['name' => 'shared_editor', 'guard_name' => 'web', 'team_id' => $site->getKey()]);
        $operatorRole = Role::query()->create(['name' => 'site_operator', 'guard_name' => 'web', 'team_id' => $site->getKey()]);
        $operatorRole->givePermissionTo(Permission::findOrCreate('view_any_role', 'web'));

        $make = function (Site $forSite, Role $role): RealSiteScopedAdminResourceUser {
            $user = new RealSiteScopedAdminResourceUser;
            $user->forceFill(['name' => 'Person', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
            $user->assignRoleForSite($forSite, $role);

            return $user->refresh();
        };

        $operator = $make($site, $operatorRole);
        $make($site, $shared);
        $make($foreignSite, $shared);
        $registrar->setPermissionsTeamId($site->getKey());

        test()->actingAs($operator);

        Livewire::test(ListRoles::class)
            ->assertTableColumnStateSet('users_count', 1, record: $shared);
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
    }
});
