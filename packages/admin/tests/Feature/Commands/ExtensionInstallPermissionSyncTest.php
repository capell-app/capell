<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

it('creates admin permissions for the super admin only when an extension is installed from the command line', function (): void {
    // Bug caught: capell:extension-install never created the permissions for the admin screens an extension adds, so a
    // super admin without a Gate bypass got 403 on them until someone ran capell:admin-sync-permissions by hand.
    // An app without Shield's plugin has no super admin Gate bypass, so the super admin needs real permission records.
    config()->set('filament-shield.super_admin.define_via_gate', false);
    config()->set('testing.super_admin_gate_bypass', false);
    // The screen's permissions do not exist yet, as for a resource a newly installed extension brings.
    Permission::query()->where('name', 'like', '%:Activity')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $superAdmin = $this->createUserWithRole('super_admin');
    $editor = $this->createUserWithRole(Role::findOrCreate('editor', 'web'));

    CapellCore::registerPackage('vendor/fixture-admin-extension');
    artisanCommand('capell:extension-install', ['extension' => 'vendor/fixture-admin-extension'])->assertSuccessful();

    $this->actingAs($superAdmin)->get(ActivityResource::getUrl('index'))->assertOk();
    $this->actingAs($editor)->get(ActivityResource::getUrl('index'))->assertForbidden();
    expect(Role::findByName('editor', 'web')->permissions()->count())->toBe(0);
});
