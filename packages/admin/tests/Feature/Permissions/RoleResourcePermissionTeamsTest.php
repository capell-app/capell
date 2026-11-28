<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Site;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->forgetUser();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it('exposes only the selected teams role definitions to site operators', function (): void {
    $first = Site::factory()->create();
    $second = Site::factory()->create();
    $own = Role::query()->create(['name' => 'own-editor', 'guard_name' => 'web', 'team_id' => $first->getKey()]);
    Role::query()->create(['name' => 'foreign-editor', 'guard_name' => 'web', 'team_id' => $second->getKey()]);
    Role::query()->create(['name' => 'global-template', 'guard_name' => 'web', 'team_id' => null]);
    $user = RealSiteScopedAdminResourceUser::query()->create(['name' => 'Scoped user', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);
    $user->assignRoleForSite($first, $own);

    auth()->setUser($user);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($first->getKey());

    expect(RoleResource::getEloquentQuery()->pluck('id')->all())->toBe([$own->getKey()]);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    expect(RoleResource::getEloquentQuery()->exists())->toBeFalse();
});
