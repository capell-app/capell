<?php

declare(strict_types=1);

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Site;
use Illuminate\Auth\GenericUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

afterEach(function (): void {
    setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

function siteAbilityPerson(string $who, Site $site, Site $other): TeamScopedPanelUser
{
    $person = TeamScopedPanelUser::query()->create(['name' => $who, 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);
    $permission = Permission::findOrCreate('Update:Example', 'web');
    $editor = Role::query()->firstOrCreate(['name' => 'example-editor', 'guard_name' => 'web'])->givePermissionTo($permission);
    $superAdmin = Role::query()->firstOrCreate(['name' => config()->string('capell.roles.super_admin', 'super_admin'), 'guard_name' => 'web'])->givePermissionTo($permission);

    match ($who) {
        'super admin' => $person->assignGlobalRole($superAdmin->name),
        'every site' => $person->assignGlobalRole($editor->name),
        'this site' => $person->assignRoleForSite($site, $editor),
        'other site' => $person->assignRoleForSite($other, $editor),
        default => null,
    };
    setPermissionsTeamId(null);

    return $person;
}

it('answers for one site as the account itself does', function (string $who, bool $here, bool $elsewhere, bool $siteRoles): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    [$site, $other] = [Site::factory()->createOne(), Site::factory()->createOne()];
    $person = siteAbilityPerson($who, $site, $other);
    config(['permission.teams' => $siteRoles]);
    resolve(PermissionRegistrar::class)->teams = $siteRoles;

    expect(CapellAbility::allowsOnSite($person, 'Update:Example', $site))->toBe($here)->toBe($person->hasPermissionForSite($site, 'Update:Example'))
        ->and(CapellAbility::allowsOnSite($person, 'Update:Example', $other))->toBe($elsewhere)->toBe($person->hasPermissionForSite($other, 'Update:Example'))
        ->and(CapellAbility::allowsOnSite($person, 'Unknown:Example', $site))->toBeFalse()->toBe($person->hasPermissionForSite($site, 'Unknown:Example'));
})->with([
    // Where roles are kept for each site, a role without a site is not one of them.
    'super admin, roles kept for each site' => ['super admin', false, false, true],
    'super admin, roles without a site' => ['super admin', true, true, false],
    'a role on every site, roles kept for each site' => ['every site', false, false, true],
    'a role on every site, roles without a site' => ['every site', true, true, false],
    'a role on this site, roles kept for each site' => ['this site', true, false, true],
    'a role on this site, roles without a site' => ['this site', true, false, false],
    'a role on the other site, roles kept for each site' => ['other site', false, true, true],
    'a role on the other site, roles without a site' => ['other site', false, true, false],
    'no role, roles kept for each site' => ['no role', false, false, true],
    'no role, roles without a site' => ['no role', false, false, false],
]);

it('gives nothing to somebody who cannot hold a role on a site', function (): void {
    $site = Site::factory()->createOne();

    expect(CapellAbility::allowsOnSite(null, 'Update:Example', $site))->toBeFalse()
        ->and(CapellAbility::allowsOnSite(new GenericUser(['id' => 7]), 'Update:Example', $site))->toBeFalse();
});
