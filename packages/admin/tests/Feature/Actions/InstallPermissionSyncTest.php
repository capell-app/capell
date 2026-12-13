<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Policies\RolePolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

// `capell:install` syncs permissions in the process that installs the admin package, so the panel was registered
// before the package counted as installed and holds none of Capell's resources (CapellAdminPlugin registers them
// only once it is). A fresh install then had no Role permissions, and the super admin got 403 on the Roles screen.
it('gives the super admin the Roles screen on a fresh install, though the panel registered no resources yet', function (): void {
    // The real permission records and the shipped Role policy decide, not the suite's super admin bypass or fixture policy.
    config()->set('testing.super_admin_gate_bypass', false);
    Gate::policy(Role::class, RolePolicy::class);
    Role::query()->delete();
    Permission::query()->where('name', 'like', '%:Role')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $panel = Filament::getPanel('admin');
    throw_unless($panel instanceof Panel, RuntimeException::class);
    $registered = $panel->getResources();
    (fn (): array => $this->resources = [])->call($panel);

    try {
        SyncCapellPermissionsAction::run(PermissionSyncMode::Install);
    } finally {
        (fn (): array => $this->resources = $registered)->call($panel);
    }

    $rolePermissions = Permission::query()->where('name', 'like', '%:Role')->pluck('name')->all();

    expect($rolePermissions)->toContain('ViewAny:Role')
        ->and($rolePermissions)->toContain('Update:Role')
        ->and($rolePermissions)->toContain('Create:Role');

    $this->actingAsAdmin();

    expect(RoleResource::canAccess())->toBeTrue();
    Livewire::test(ListRoles::class)->assertSuccessful();
});
