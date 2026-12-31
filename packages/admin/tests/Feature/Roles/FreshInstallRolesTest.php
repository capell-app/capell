<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Policies\RolePolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

// The permission sync a fresh install runs (capell:install and the setup wizard), on a database with no roles yet.
beforeEach(function (): void {
    // The real permission records and the shipped Role policy decide, not the suite's super admin bypass or fixture policy.
    config()->set('testing.super_admin_gate_bypass', false);
    Gate::policy(Role::class, RolePolicy::class);
    Role::query()->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);
});

it('creates exactly the three default roles on a fresh install, besides the super admin and the hidden panel role', function (): void {
    $names = Role::query()->pluck('name')->sort()->values()->all();

    $expected = [
        ...array_map(static fn (RolePreset $role): string => $role->roleName(), RolePreset::cases()),
        'super_admin',
        Utils::getPanelUserRoleName(),
    ];
    sort($expected);

    expect($names)->toBe($expected);
});

it('lists only the three default roles and the super admin on a fresh install', function (): void {
    $this->actingAsAdmin();

    $listed = Role::query()->whereIn('name', [
        ...array_map(static fn (RolePreset $role): string => $role->roleName(), RolePreset::cases()),
        'super_admin',
    ])->get();

    Livewire::test(ListRoles::class)
        ->assertCanSeeTableRecords($listed)
        ->assertCountTableRecords(4);
});

it('opens each default role from a fresh install without the permission grid', function (RolePreset $role): void {
    $this->actingAsAdmin();
    $record = Role::query()->where('name', $role->roleName())->firstOrFail();

    Livewire::test(EditRole::class, ['record' => $record->getKey()])
        ->assertSee(__('capell-admin::role_presets.custom_hint'))
        ->assertDontSee(__('capell-admin::role_editor.search_placeholder'))
        ->assertActionHidden('resetRolePermissions');
})->with(RolePreset::cases());

it('names a role in the German upgrade notes as the role list shows it', function (RolePreset $preset, string $shown): void {
    $this->actingAsAdmin();
    app()->setLocale('de');

    Livewire::test(ListRoles::class)->assertTableColumnFormattedStateSet('name', $shown, Role::findByName($preset->roleName()));

    expect((string) __('capell-admin::message.administrator_permissions_gained'))->toContain('„' . $shown . '“');
})->with([
    'Author' => [RolePreset::Author, 'Author'],
    'Editor' => [RolePreset::Editor, 'Editor'],
]);
