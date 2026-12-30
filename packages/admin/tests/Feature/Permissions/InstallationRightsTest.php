<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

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

/**
 * Somebody with one role on each of the given sites, who works on the first of them now.
 *
 * @param  list<array{Site, list<string>}>  $roles
 */
function personWorkingOn(array $roles): RealSiteScopedAdminResourceUser
{
    $user = RealSiteScopedAdminResourceUser::query()->create(['name' => 'Site person', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);

    foreach ($roles as [$site, $permissions]) {
        $role = Role::query()->create(['name' => fake()->unique()->slug(), 'guard_name' => 'web', 'team_id' => null]);
        $role->givePermissionTo(array_map(static fn (string $name): PermissionContract => Permission::findOrCreate($name, 'web'), $permissions));
        $user->assignRoleForSite($site, $role);
    }

    auth()->setUser($user);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($roles[0][0]->getKey());

    return $user;
}

it('counts the extensions and the upgrade right only for somebody who looks after every site', function (CapellPermission $right): void {
    [$first, $second] = Site::factory()->count(2)->create()->all();
    $name = $right->name();

    $user = personWorkingOn([[$first, [$name]]]);
    expect($user->can($name))->toBeTrue()
        ->and(CapellAbility::allows($name))->toBeFalse('a role on one of two sites');

    personWorkingOn([[$first, [$name]], [$second, ['View:Page']]]);
    expect(CapellAbility::allows($name))->toBeFalse('the right on one site and another role on the other');

    personWorkingOn([[$first, [$name]], [$second, [$name]]]);
    expect(CapellAbility::allows($name))->toBeTrue('the right on both sites');
})->with([
    'extensions' => [CapellPermission::ManageExtensions],
    'upgrades' => [CapellPermission::RunUpgrades],
]);

it('counts the right on the only site there is, until there is a second one', function (): void {
    personWorkingOn([[Site::factory()->createOne(), [ExtensionsPage::MANAGE_PERMISSION]]]);
    expect(ExtensionsPage::canManageExtensions())->toBeTrue();

    Site::factory()->createOne();
    expect(ExtensionsPage::canManageExtensions())->toBeFalse();
});

it('leaves the rights that belong to one site as they are', function (): void {
    [$first] = Site::factory()->count(2)->create()->all();
    personWorkingOn([[$first, [CapellPermission::PublishPage->name()]]]);

    expect(CapellAbility::allows(CapellPermission::PublishPage->name()))->toBeTrue();
});

it('says on the role screen for whom these rights count', function (): void {
    test()->actingAsAdmin();

    Livewire::test(CreateRole::class)->assertSee(__('capell-admin::site_permissions.every_site_only'));
});
