<?php

declare(strict_types=1);

use Capell\Admin\Exceptions\ProtectedAccountException;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Support\SiteScopedUserFactory;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Policies\UserPolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;

use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('refuses to bulk delete your own account from the Users list', function (): void {
    test()->actingAsAdmin();
    $self = test()->authenticatedUser();
    test()->createUserWithRole('super_admin');
    $other = test()->createUser();

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$self->getKey(), $other->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(__('capell-admin::users_list.protection.own_account'));

    assertModelExists($self);
    assertModelExists($other);
});

it('refuses to bulk delete the last super admin', function (): void {
    // A site admin who may delete people on their site, sharing it with the only super admin.
    Gate::policy(User::class, UserPolicy::class);
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    $actor = SiteScopedUserFactory::create($site, ['view_any_user', 'view_user', 'delete_user', 'delete_any_user']);
    $onlySuperAdmin = SiteScopedUserFactory::create($site);
    PermissionTeamContext::run(null, fn (): mixed => $onlySuperAdmin->assignRole(Role::findOrCreate('super_admin', 'web')));
    test()->actingAs($actor);

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$onlySuperAdmin->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(__('capell-admin::users_list.protection.last_super_admin'));

    assertModelExists($onlySuperAdmin);
});

it('still bulk deletes a super admin while another one remains', function (): void {
    test()->actingAsAdmin();
    $otherSuperAdmin = test()->createUserWithRole('super_admin');

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$otherSuperAdmin->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    assertModelMissing($otherSuperAdmin);
});

it('refuses to untick Super admin on your own account, even when it is not the last one', function (bool $another): void {
    test()->actingAsAdmin();
    $self = test()->authenticatedUser();

    if ($another) {
        test()->createUserWithRole('super_admin');
    }

    Livewire::test(EditUser::class, ['record' => $self->getKey()])
        ->assertFormFieldDisabled('roles')
        ->fillForm(['name' => $self->name, 'email' => $self->email, 'roles' => []])
        ->call('save')
        ->assertHasFormErrors(['roles']);

    expect(expectPresent($self->fresh())->hasRole('super_admin'))->toBeTrue();
})->with(['the last super admin' => [false], 'one of two super admins' => [true]]);

it('lets another super admin take the role over once someone else holds it', function (): void {
    test()->actingAsAdmin();
    $leaving = test()->createUserWithRole('super_admin');

    Livewire::test(EditUser::class, ['record' => $leaving->getKey()])
        ->fillForm(['name' => $leaving->name, 'email' => $leaving->email, 'roles' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(expectPresent($leaving->fresh())->hasRole('super_admin'))->toBeFalse();
});

it('refuses to take Super admin off the last person who holds it', function (): void {
    test()->actingAsAdmin();
    $only = test()->authenticatedUser();
    $role = (int) Role::findByName('super_admin', 'web')->getKey();

    expect(SuperAdminProtection::roleChangeRefusal($only, []))->toBe(__('capell-admin::users_list.protection.last_super_admin_role'))
        ->and(SuperAdminProtection::roleChangeRefusal($only, [$role]))->toBeNull();
});

it('stops any signed-in delete of the last super admin at the model', function (): void {
    $onlySuperAdmin = test()->createUserWithRole('super_admin');
    test()->actingAs(test()->createUser());

    expect(fn (): ?bool => $onlySuperAdmin->delete())
        ->toThrow(ProtectedAccountException::class, __('capell-admin::users_list.protection.last_super_admin'));

    assertModelExists($onlySuperAdmin);
});

it('refuses to rename the Super admin role, which would strip every super admin at once', function (): void {
    test()->actingAsAdmin();
    $self = test()->authenticatedUser();
    $role = Role::findByName('super_admin', 'web');

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'former_super_admin'])
        ->call('save')
        ->assertHasFormErrors(['name']);

    expect($role->fresh()?->name)->toBe('super_admin')
        ->and(expectPresent($self->fresh())->hasRole('super_admin'))->toBeTrue();
});

it('stops any signed-in rename or guard move of the Super admin role at the model', function (): void {
    test()->actingAsAdmin();
    $role = Role::findByName('super_admin', 'web');

    expect(fn (): bool => $role->forceFill(['guard_name' => 'api'])->save())
        ->toThrow(ProtectedAccountException::class, __('capell-admin::users_list.protection.super_admin_role_rename'));

    expect($role->fresh()?->guard_name)->toBe('web');
});

it('still renames an ordinary role', function (): void {
    test()->actingAsAdmin();
    $role = Role::findOrCreate('content_team', 'web');

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'content_editors'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()?->name)->toBe('content_editors');
});
