<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Exceptions\ProtectedAccountException;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('admin');

const CEILING_HELD = 'PageExport';
const CEILING_BEYOND = 'SiteExport';
// Held by a role but on no list the form shows, as a package's permission can be.
const CEILING_UNSEEN = 'package.unlisted';

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach ([CEILING_HELD, CEILING_BEYOND, ...ceilingRolePermissions()] as $name) {
        Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
});

/**
 * The names that open the role screens: the Shield names in the host's configured
 * case and separator, plus the snake-case ones the test application's own Role
 * policy checks.
 *
 * @return list<string>
 */
function ceilingRolePermissions(): array
{
    $permissions = Utils::getConfig()->permissions;

    return array_values(array_unique([
        ...array_map(
            fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $permissions->separator, subject: 'Role', case: $permissions->case),
            ['view', 'view_any', 'create', 'update'],
        ),
        'view_role', 'view_any_role', 'create_role', 'update_role',
    ]));
}

/** @return list<string> */
function ceilingRoleNames(): array
{
    return array_values(Role::query()->orderBy('name')->pluck('name')->all());
}

it('refuses a new role that carries a permission its creator does not hold', function (): void {
    $actor = test()->createUserWithPermission([...ceilingRolePermissions(), CEILING_HELD]);
    test()->actingAs($actor);

    expect(RoleResource::canCreate())->toBeTrue();

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'escalated', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_HELD, CEILING_BEYOND]])
        ->call('create')
        ->assertHasErrors(['data.name']);

    expect(ceilingRoleNames())->not->toContain('escalated');

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'within-ceiling', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_HELD]])
        ->call('create')
        ->assertHasNoErrors();

    expect(Role::findByName('within-ceiling', 'web')->permissions->pluck('name')->all())->toBe([CEILING_HELD]);
});

it('saves a role only when its editor holds everything on it and everything they add', function (): void {
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_HELD, CEILING_BEYOND]);

    $actor = test()->createUserWithPermission([...ceilingRolePermissions(), CEILING_HELD]);
    test()->actingAs($actor);

    expect(RoleResource::canEdit($role))->toBeTrue();

    // A new name, one permission fewer, or no change at all: a role above their own stays as it is.
    foreach ([['renamed', [CEILING_HELD, CEILING_BEYOND]], ['content_manager', [CEILING_BEYOND]], ['content_manager', [CEILING_HELD, CEILING_BEYOND]]] as [$name, $permissions]) {
        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->fillForm(['name' => $name, 'custom_permissions_tab' => $permissions])
            ->call('save')
            ->assertHasErrors(['data.name'])
            ->assertSee('Content manager allows more than your own role does, so you cannot change it. Ask a super admin to make the change.');
    }

    expect($role->refresh()->name)->toBe('content_manager')
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe([CEILING_HELD, CEILING_BEYOND]);

    $other = Role::query()->firstOrCreate(['name' => 'plain', 'guard_name' => 'web']);

    Livewire::test(EditRole::class, ['record' => $other->getKey()])
        ->fillForm(['name' => 'plain', 'custom_permissions_tab' => [CEILING_BEYOND]])
        ->call('save')
        ->assertHasErrors(['data.name']);

    expect($other->refresh()->permissions)->toHaveCount(0);

    Livewire::test(EditRole::class, ['record' => $other->getKey()])
        ->fillForm(['name' => 'plainer', 'custom_permissions_tab' => [CEILING_HELD]])
        ->call('save')
        ->assertHasNoErrors();

    expect($other->refresh()->name)->toBe('plainer')
        ->and($other->permissions->pluck('name')->all())->toBe([CEILING_HELD]);
});

it('keeps a role on its guard, whoever saves it', function (bool $superAdmin): void {
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_HELD]);

    $superAdmin
        ? test()->actingAsAdmin()
        : test()->actingAs(test()->createUserWithPermission([...ceilingRolePermissions(), CEILING_HELD]));

    foreach (['admin', '', null] as $guard) {
        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->set('data.guard_name', $guard)
            ->set('data.name', 'renamed')
            ->call('save')
            ->assertHasErrors(['data.name']);
    }

    $role->refresh();

    expect($role->only(['name', 'guard_name']))->toBe(['name' => 'content_manager', 'guard_name' => 'web'])
        ->and($role->permissions->pluck('name')->all())->toBe([CEILING_HELD])
        ->and(Permission::query()->where('guard_name', '!=', 'web')->exists())->toBeFalse();
})->with(['a super admin' => true, 'a role editor' => false]);

it('keeps a permission the form does not show on every save', function (bool $superAdmin): void {
    Permission::query()->firstOrCreate(['name' => CEILING_UNSEEN, 'guard_name' => 'web']);
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_HELD, CEILING_UNSEEN]);

    $superAdmin
        ? test()->actingAsAdmin()
        : test()->actingAs(test()->createUserWithPermission([...ceilingRolePermissions(), CEILING_HELD, CEILING_UNSEEN]));

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertDontSee(CEILING_UNSEEN)
        ->assertSee(__('capell-admin::generic.role_permissions_no_changes'))
        ->fillForm(['name' => 'renamed', 'custom_permissions_tab' => []])
        ->assertSee('0 added, 1 removed')
        ->call('save')
        ->assertHasNoErrors();

    expect($role->refresh()->name)->toBe('renamed')
        ->and($role->permissions->pluck('name')->all())->toBe([CEILING_UNSEEN]);
})->with(['a super admin' => true, 'a role editor who holds it' => false]);

it('says who can change a role whose unseen permission is beyond the editor', function (): void {
    Permission::query()->firstOrCreate(['name' => CEILING_UNSEEN, 'guard_name' => 'web']);
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_HELD, CEILING_UNSEEN]);

    test()->actingAs(test()->createUserWithPermission([...ceilingRolePermissions(), CEILING_HELD]));

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'renamed'])
        ->call('save')
        ->assertHasErrors(['data.name'])
        ->assertSee('Ask a super admin to make the change.')
        ->assertDontSee(CEILING_UNSEEN);

    expect($role->refresh()->name)->toBe('content_manager')
        ->and($role->permissions)->toHaveCount(2);
});

it('lets a super admin put any permission on a role', function (): void {
    test()->actingAsAdmin();

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'unrestricted', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_BEYOND]])
        ->call('create')
        ->assertHasNoErrors();

    expect(Role::findByName('unrestricted', 'web')->permissions->pluck('name')->all())->toBe([CEILING_BEYOND]);
});

it('measures the ceiling in the role team, not in another site the editor belongs to', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    try {
        $siteA = Site::factory()->withTranslations()->create();
        $siteB = Site::factory()->withTranslations()->create();
        $actor = TeamScopedPanelUser::query()->create(['name' => 'Two-site editor', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);

        $roleAdmin = Role::query()->firstOrCreate(['name' => 'role-admin', 'guard_name' => 'web']);
        $roleAdmin->syncPermissions(ceilingRolePermissions());
        $rich = Role::query()->firstOrCreate(['name' => 'rich-editor', 'guard_name' => 'web']);
        $rich->syncPermissions([CEILING_HELD, CEILING_BEYOND]);

        $actor->assignRoleForSite($siteA, $roleAdmin);
        $actor->assignRoleForSite($siteA, $rich);
        $actor->assignRoleForSite($siteB, $roleAdmin);

        setPermissionsTeamId($siteB->getKey());
        test()->actingAs($actor);

        expect(RoleResource::canCreate())->toBeTrue();

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'borrowed', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_BEYOND]])
            ->call('create')
            ->assertHasErrors(['data.name']);

        expect(ceilingRoleNames())->not->toContain('borrowed');

        setPermissionsTeamId($siteA->getKey());
        test()->actingAs($actor->refresh());

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'own-team', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_BEYOND]])
            ->call('create')
            ->assertHasNoErrors();

        expect(ceilingRoleNames())->toContain('own-team');
    } finally {
        setPermissionsTeamId(null);
        resolve(PermissionRegistrar::class)->teams = false;
        config(['permission.teams' => false]);
    }
});

it('lets nobody remove, reset or delete what they do not hold themselves', function (): void {
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_HELD, CEILING_BEYOND]);

    $lesser = Role::query()->firstOrCreate(['name' => 'lesser', 'guard_name' => 'web']);
    $lesser->syncPermissions([CEILING_HELD]);
    Permission::query()->firstOrCreate(['name' => 'delete_role', 'guard_name' => 'web']);
    Permission::query()->firstOrCreate(['name' => 'delete_any_role', 'guard_name' => 'web']);
    Permission::query()->firstOrCreate(['name' => 'Update:Page', 'guard_name' => 'web']);
    $editor = Role::query()->firstOrCreate(['name' => RolePreset::Editor->roleName(), 'guard_name' => 'web']);
    $editor->syncPermissions([]);

    $actor = test()->createUserWithPermission([...ceilingRolePermissions(), 'delete_role', 'delete_any_role', CEILING_HELD]);
    test()->actingAs($actor);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['name' => 'content_manager', 'guard_name' => 'web', 'custom_permissions_tab' => [CEILING_HELD]])
        ->call('save')
        ->assertHasErrors(['data.name'])
        ->assertActionHidden('delete');

    expect($role->refresh()->permissions)->toHaveCount(2);

    Livewire::test(EditRole::class, ['record' => $editor->getKey()])
        ->callAction('resetRolePermissions')
        ->assertHasErrors(['data.name']);

    expect($editor->refresh()->permissions)->toHaveCount(0)
        ->and(fn () => $role->delete())->toThrow(ProtectedAccountException::class, 'Content manager');

    Livewire::test(ListRoles::class)
        ->assertTableActionHidden('delete', $role)
        ->assertTableActionVisible('delete', $lesser)
        ->callTableBulkAction('delete', [$role->getKey(), $lesser->getKey()])
        ->assertNotified('You cannot delete a role that allows more than your own: Content manager.');

    expect(ceilingRoleNames())->toContain('content_manager', 'lesser');

    Livewire::test(ListRoles::class)->callTableAction('delete', $lesser);

    expect(ceilingRoleNames())->not->toContain('lesser');
});

it('lets a super admin reset and delete any role', function (): void {
    $role = Role::query()->firstOrCreate(['name' => 'content_manager', 'guard_name' => 'web']);
    $role->syncPermissions([CEILING_BEYOND]);

    $editor = Role::query()->firstOrCreate(['name' => RolePreset::Editor->roleName(), 'guard_name' => 'web']);
    $editor->syncPermissions([CEILING_BEYOND]);

    test()->actingAsAdmin();

    Livewire::test(EditRole::class, ['record' => $editor->getKey()])
        ->callAction('resetRolePermissions')
        ->assertHasNoErrors();
    Livewire::test(ListRoles::class)->callTableAction('delete', $role);

    expect($editor->refresh()->permissions->pluck('name')->all())->not->toContain(CEILING_BEYOND)
        ->and(ceilingRoleNames())->not->toContain('content_manager');
});
