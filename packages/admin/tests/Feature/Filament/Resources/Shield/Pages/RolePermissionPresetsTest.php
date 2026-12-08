<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourcePermissionPreset;
use Capell\Admin\Enums\RoleTemplate;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Schemas\RolePermissionPresetsSchema;
use Capell\Admin\Support\Roles\RolePermissionAreas;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @return array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}
 */
function firstRoleEditorEntity(): array
{
    $entity = RolePermissionAreas::grouped()[0]['entities'][0] ?? null;

    throw_unless(is_array($entity), RuntimeException::class, 'Expected at least one Shield resource on the role form.');

    return $entity;
}

/**
 * @return array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}
 */
function secondRoleEditorEntity(): array
{
    $entities = array_merge(...array_map(static fn (array $group): array => $group['entities'], RolePermissionAreas::grouped()));
    $entity = $entities[1] ?? null;

    throw_unless(is_array($entity), RuntimeException::class, 'Expected at least two Shield resources on the role form.');

    return $entity;
}

/** @return list<string> */
function sortedRolePermissionNames(string $roleName): array
{
    $names = Role::query()->where('name', $roleName)->where('guard_name', 'web')->firstOrFail()->permissions->pluck('name')->all();
    sort($names);

    return $names;
}

/** @return list<string> */
function sortedPermissionTableNames(): array
{
    $names = Permission::query()->pluck('name')->all();
    sort($names);

    return $names;
}

it('saves exactly the permissions a template sets, and no names from the template, search or preset fields', function (): void {
    $permissionsBefore = sortedPermissionTableNames();

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'site_editor', 'guard_name' => 'web'])
        ->set('data.' . RolePermissionPresetsSchema::TEMPLATE_FIELD, RoleTemplate::Editor->value)
        ->set('data.' . RolePermissionPresetsSchema::SEARCH_FIELD, 'page')
        ->call('create')
        ->assertHasNoFormErrors();

    $expected = [];

    foreach (RolePermissionAreas::grouped() as $group) {
        $preset = RoleTemplate::Editor->presetFor($group['area']);

        foreach ($group['entities'] as $entity) {
            $expected = [...$expected, ...$preset->permissionNames($entity['permissions'])];
        }
    }

    $expected = array_values(array_unique($expected));
    sort($expected);

    $created = array_values(array_diff(sortedPermissionTableNames(), $permissionsBefore));

    expect($expected)->not->toBe([])
        ->and(sortedRolePermissionNames('site_editor'))->toBe($expected)
        ->and(array_diff($created, $expected))->toBe([]);
});

it('saves a preset on the searched resource and keeps permissions on resources the search hides', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');
    $entity = firstRoleEditorEntity();
    $other = secondRoleEditorEntity();
    $otherNames = ResourcePermissionPreset::View->permissionNames($other['permissions']);

    foreach ($otherNames as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $permissionsBefore = sortedPermissionTableNames();

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.' . RolePermissionPresetsSchema::SEARCH_FIELD, mb_strtolower($entity['label']))
        ->set('data.' . RolePermissionAreas::presetField($entity['resourceFqcn']), ResourcePermissionPreset::Full->value)
        ->call('save')
        ->assertHasNoFormErrors();

    $expected = array_values(array_unique([...ResourcePermissionPreset::Full->permissionNames($entity['permissions']), ...$otherNames]));
    sort($expected);

    expect($otherNames)->not->toBe([])
        ->and(sortedRolePermissionNames('content_manager'))->toBe($expected)
        ->and(array_values(array_diff(sortedPermissionTableNames(), $permissionsBefore, $expected)))->toBe([]);
});

it('refuses a template that grants a Website permission its editor does not hold', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $config = Utils::getConfig()->permissions;
    $rolePermissions = [
        ...array_map(
            static fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(affix: $affix, separator: $config->separator, subject: 'Role', case: $config->case),
            ['view', 'view_any', 'create', 'update'],
        ),
        'view_role', 'view_any_role', 'create_role', 'update_role',
    ];
    $templateNames = [];
    $websiteNames = [];

    foreach (RolePermissionAreas::grouped() as $group) {
        $names = [];

        foreach ($group['entities'] as $entity) {
            $names = [...$names, ...RoleTemplate::Editor->presetFor($group['area'])->permissionNames($entity['permissions'])];
        }

        $templateNames = [...$templateNames, ...$names];

        if ($group['area'] === NavigationGroupEnum::Website) {
            $websiteNames = $names;
        }
    }

    throw_if($websiteNames === [], RuntimeException::class, 'Expected Website resources on the role form.');

    $withheld = $websiteNames[0];

    foreach (array_unique([...$rolePermissions, ...$templateNames]) as $name) {
        Permission::findOrCreate($name, 'web');
    }

    test()->actingAs(test()->createUserWithPermission(array_values(array_diff(array_unique([...$rolePermissions, ...$templateNames]), [$withheld]))));

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'escalated_editor', 'guard_name' => 'web'])
        ->set('data.' . RolePermissionPresetsSchema::TEMPLATE_FIELD, RoleTemplate::Editor->value)
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect(Role::query()->where('name', 'escalated_editor')->exists())->toBeFalse();
});

it('shows the preset a saved role matches, and Custom once a single tick changes', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');
    $entity = firstRoleEditorEntity();
    $viewNames = ResourcePermissionPreset::View->permissionNames($entity['permissions']);

    foreach ($viewNames as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $presetPath = 'data.' . RolePermissionAreas::presetField($entity['resourceFqcn']);

    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertSet($presetPath, ResourcePermissionPreset::View->value);

    $page->set('data.' . $entity['resourceFqcn'], array_slice($viewNames, 0, 1))
        ->assertSet($presetPath, count($viewNames) > 1 ? ResourcePermissionPreset::Custom->value : ResourcePermissionPreset::View->value);
});

it('moves every resource to Full when select all is turned on', function (): void {
    $role = Role::findOrCreate('content_manager', 'web');
    $entity = firstRoleEditorEntity();

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.select_all', true)
        ->assertSet('data.' . RolePermissionAreas::presetField($entity['resourceFqcn']), ResourcePermissionPreset::Full->value);
});
