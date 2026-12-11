<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// The Core half moves embedded role assignments; the admin half moves standalone Spatie roles.
function runThreeDefaultRolesMigration(): void
{
    $core = require dirname(__DIR__, 4) . '/core/database/migrations/2026_12_10_000020_move_people_to_the_three_default_roles.php';
    $admin = require dirname(__DIR__, 3) . '/database/migrations/2026_12_10_000030_move_standalone_roles_to_the_three_default_roles.php';
    $core->up();
    $admin->up();

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

function rollBackThreeDefaultRolesMigration(): void
{
    $core = require dirname(__DIR__, 4) . '/core/database/migrations/2026_12_10_000020_move_people_to_the_three_default_roles.php';
    $admin = require dirname(__DIR__, 3) . '/database/migrations/2026_12_10_000030_move_standalone_roles_to_the_three_default_roles.php';
    $admin->down();

    $core->down();

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

afterEach(function (): void {
    config(['capell.install.mode' => 'standalone']);
});

/** @return list<string> */
function standaloneRoleNames(User $user): array
{
    $names = DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_has_roles.model_id', $user->getKey())
        ->pluck('roles.name')
        ->all();
    sort($names);

    return $names;
}

it('maps every old standalone role: admin to administrator, editor kept, developer switched on and kept, custom roles untouched', function (): void {
    $guard = 'web';
    $admin = Role::findOrCreate('admin', $guard);
    $admin->givePermissionTo(Permission::findOrCreate('Update:Site', $guard));
    Role::findOrCreate('editor', $guard);
    $developer = Role::findOrCreate('developer', $guard);
    $developer->givePermissionTo(Permission::findOrCreate('Update:Blueprint', $guard));

    $custom = Role::findOrCreate('Newsletter writer', $guard);
    $custom->givePermissionTo(Permission::findOrCreate('View:Page', $guard));

    $wasAdmin = User::factory()->createOne();
    $wasAdmin->assignRole('admin');

    $wasEditor = User::factory()->createOne();
    $wasEditor->assignRole('editor');

    $wasDeveloperAndEditor = User::factory()->createOne();
    $wasDeveloperAndEditor->assignRole('developer', 'editor');

    $onlyDeveloper = User::factory()->createOne();
    $onlyDeveloper->assignRole('developer');

    $wasCustom = User::factory()->createOne();
    $wasCustom->assignRole('Newsletter writer');

    runThreeDefaultRolesMigration();

    expect(Role::query()->where('name', 'admin')->exists())->toBeFalse()
        ->and(standaloneRoleNames($wasAdmin))->toBe(['administrator'])
        ->and(Role::findByName('administrator', $guard)->hasPermissionTo('Update:Site'))->toBeTrue()
        ->and(standaloneRoleNames($wasEditor))->toBe(['editor'])
        ->and(standaloneRoleNames($wasDeveloperAndEditor))->toBe(['developer', 'editor'])
        ->and(DeveloperTools::switchedOnFor($wasDeveloperAndEditor->fresh()))->toBeTrue()
        // Someone whose only role was developer keeps it and everything it held.
        ->and(standaloneRoleNames($onlyDeveloper))->toBe(['developer'])
        ->and($onlyDeveloper->fresh()->hasPermissionTo('Update:Blueprint'))->toBeTrue()
        ->and(DeveloperTools::switchedOnFor($onlyDeveloper->fresh()))->toBeTrue()
        ->and(DeveloperTools::switchedOnFor($wasEditor->fresh()))->toBeFalse()
        ->and(standaloneRoleNames($wasCustom))->toBe(['Newsletter writer'])
        ->and(Role::findByName('Newsletter writer', $guard)->permissions()->pluck('name')->all())->toBe(['View:Page']);
});

it('maps the role names an install configured for admin and developer', function (): void {
    config(['capell.roles.admin' => 'site-boss', 'capell.roles.developer' => 'builder']);
    Role::findOrCreate('site-boss', 'web');
    Role::findOrCreate('builder', 'web');
    Role::findOrCreate('admin', 'web');
    $boss = User::factory()->createOne();
    $boss->assignRole('site-boss');

    $builder = User::factory()->createOne();
    $builder->assignRole('builder');

    $plainAdmin = User::factory()->createOne();
    $plainAdmin->assignRole('admin');

    try {
        runThreeDefaultRolesMigration();
    } finally {
        config(['capell.roles.admin' => null, 'capell.roles.developer' => null]);
    }

    expect(standaloneRoleNames($boss))->toBe(['administrator'])
        ->and(DeveloperTools::switchedOnFor($builder->fresh()))->toBeTrue()
        // A role that only happens to be called admin on such an install is a custom role.
        ->and(standaloneRoleNames($plainAdmin))->toBe(['admin']);
});

it('leaves the host roles alone in an embedded install', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $hostAdmin = Role::findOrCreate('admin', 'web');
    $hostAdmin->givePermissionTo(Permission::findOrCreate('manage-host-billing', 'web'));
    Role::findOrCreate('developer', 'web');
    $admin = User::factory()->createOne();
    $admin->assignRole('admin');

    $developer = User::factory()->createOne();
    $developer->assignRole('developer');

    runThreeDefaultRolesMigration();

    expect(Role::query()->whereIn('name', ['admin', 'developer'])->pluck('name')->sort()->values()->all())->toBe(['admin', 'developer'])
        ->and(Role::query()->where('name', 'administrator')->exists())->toBeFalse()
        ->and(standaloneRoleNames($admin))->toBe(['admin'])
        ->and(Role::findByName('admin', 'web')->hasPermissionTo('manage-host-billing'))->toBeTrue()
        ->and(standaloneRoleNames($developer))->toBe(['developer'])
        ->and(DeveloperTools::switchedOnFor($developer->fresh()))->toBeFalse();
});

it('merges admin into an administrator role that already exists, keeping what admin held', function (): void {
    Role::findOrCreate('admin', 'web')->givePermissionTo(Permission::findOrCreate('Update:Theme', 'web'));
    Role::findOrCreate('administrator', 'web');
    $both = User::factory()->createOne();
    $both->assignRole('admin', 'administrator');

    $adminOnly = User::factory()->createOne();
    $adminOnly->assignRole('admin');

    runThreeDefaultRolesMigration();

    expect(Role::query()->where('name', 'admin')->exists())->toBeFalse()
        ->and(standaloneRoleNames($both))->toBe(['administrator'])
        ->and(standaloneRoleNames($adminOnly))->toBe(['administrator'])
        ->and(Role::findByName('administrator', 'web')->hasPermissionTo('Update:Theme'))->toBeTrue();
});

it('maps every old embedded role: editor to author, publisher to editor, site admin to administrator, developer to the switch and administrator', function (): void {
    $table = TableName::resolve('capell_role_assignments');
    $site = Site::factory()->createOne();
    $writer = User::factory()->createOne();
    $developer = User::factory()->createOne();
    $row = static fn (User $user, string $template, ?int $siteId): array => [
        'assignable_type' => $user->getMorphClass(),
        'assignable_id' => (string) $user->getKey(),
        'template' => $template,
        'site_id' => $siteId,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    // One person holding the old Editor and Publisher on the same site keeps both new roles, never renamed twice.
    DB::table($table)->insert([
        $row($writer, 'editor', $site->id),
        $row($writer, 'publisher', $site->id),
        $row($writer, 'site_admin', null),
        $row($developer, 'developer', null),
    ]);

    runThreeDefaultRolesMigration();

    $held = static fn (User $user): array => DB::table($table)
        ->where('assignable_id', (string) $user->getKey())
        ->orderBy('template')
        ->get(['template', 'site_id'])
        ->map(static fn (object $assignment): string => $assignment->template . '@' . ($assignment->site_id ?? 'every'))
        ->all();

    expect($held($writer))->toBe(['administrator@every', 'author@' . $site->id, 'editor@' . $site->id])
        ->and($held($developer))->toBe(['administrator@every'])
        ->and(DeveloperTools::switchedOnFor($developer->fresh()))->toBeTrue()
        ->and(DeveloperTools::switchedOnFor($writer->fresh()))->toBeFalse();
});

it('moves nobody twice when it is rolled back and run again', function (): void {
    $table = TableName::resolve('capell_role_assignments');
    $site = Site::factory()->createOne();
    $publisher = User::factory()->createOne();
    DB::table($table)->insert([
        'assignable_type' => $publisher->getMorphClass(),
        'assignable_id' => (string) $publisher->getKey(),
        'template' => 'publisher',
        'site_id' => $site->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->createOne();
    $admin->assignRole('admin');

    runThreeDefaultRolesMigration();
    rollBackThreeDefaultRolesMigration();

    expect(DB::table($table)->where('assignable_id', (string) $publisher->getKey())->value('template'))->toBe('publisher')
        ->and(standaloneRoleNames($admin))->toBe(['admin']);

    runThreeDefaultRolesMigration();

    // The old publisher is an Editor, not demoted to Author by the second run.
    expect(DB::table($table)->where('assignable_id', (string) $publisher->getKey())->pluck('template')->all())->toBe(['editor'])
        ->and(standaloneRoleNames($admin))->toBe(['administrator']);
});
