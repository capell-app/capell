<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Core\Actions\Permissions\SyncAdminPermissionsAfterExtensionInstallAction;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

it('creates admin permissions for the super admin only when an installed extension declares none for other roles', function (): void {
    // Bug caught: capell:extension-install never created the permissions for the admin screens an extension adds, so a
    // super admin without a Gate bypass got 403 on them until someone ran capell:admin-sync-permissions by hand.
    // An app without Shield's plugin has no super admin Gate bypass, so the super admin needs real permission records.
    config()->set('filament-shield.super_admin.define_via_gate', false);
    config()->set('testing.super_admin_gate_bypass', false);
    // The screen's permissions do not exist yet, as for a resource a newly installed extension brings.
    Permission::query()->where('name', 'like', '%:Activity')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->freezeSecond();
    $superAdmin = $this->createUserWithRole('super_admin');
    $editor = $this->createUserWithRole(Role::findOrCreate('editor', 'web'));

    // The sync runs in a fresh process; here that process's work runs in this one, against the same database.
    $processes = FakeProcessFactory::bind()->push(onRun: static function (): void {
        Artisan::call('capell:admin-sync-permissions', ['--mode' => 'extension', '--no-interaction' => true]);
    });

    CapellCore::registerPackage('vendor/fixture-admin-extension');
    artisanCommand('capell:extension-install', ['extension' => 'vendor/fixture-admin-extension'])->assertSuccessful();

    expect(array_map(static fn (array $command): array => array_slice($command, 1), $processes->commands()))
        ->toBe([['artisan', 'capell:admin-sync-permissions', '--mode=extension', '--added=vendor/fixture-admin-extension:' . now()->getTimestamp(), '--json', '--no-interaction'], ['artisan', 'capell:extension-files', '--no-interaction']]);
    $this->actingAs($superAdmin)->get(ActivityResource::getUrl('index'))->assertOk();
    $this->actingAs($editor)->get(ActivityResource::getUrl('index'))->assertForbidden();
    expect(Role::findByName('editor', 'web')->permissions()->count())->toBe(0);
});

it('keeps the extension installed and names the recovery command when its permission sync fails', function (): void {
    // Bug caught: a failed sync either aborted a good install or passed silently, leaving the screens refused with no
    // hint of the command that fixes them.
    $processes = FakeProcessFactory::bind()->push(exitCode: 1);
    CapellCore::registerPackage('vendor/fixture-admin-extension');

    artisanCommand('capell:extension-install', ['extension' => 'vendor/fixture-admin-extension'])
        ->expectsOutputToContain(SyncAdminPermissionsAfterExtensionInstallAction::RECOVERY_COMMAND)
        ->assertSuccessful();

    expect($processes->commands())->toHaveCount(2)
        ->and(CapellCore::isPackageInstalled('vendor/fixture-admin-extension'))->toBeTrue();
});

it('refuses an unknown sync mode instead of running an install sync that grants the default roles', function (): void {
    // Bug caught: a typo such as --mode=extention fell back to install mode, which also seeds the default
    // roles, so an extension sync could hand an editor more than the extension declares.
    $editor = Role::findOrCreate('editor', 'web');

    artisanCommand('capell:admin-sync-permissions', ['--mode' => 'extention'])
        ->expectsOutputToContain('Use one of: install, upgrade, extension.')
        ->assertFailed();

    expect($editor->permissions()->count())->toBe(0);
});
