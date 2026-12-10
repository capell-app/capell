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

function runThreeDefaultRolesMigration(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_10_000020_move_people_to_the_three_default_roles.php';
    $migration->up();

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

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

it('maps every old standalone role: admin to administrator, editor kept, developer to the switch, custom roles untouched', function (): void {
    $guard = 'web';
    $admin = Role::findOrCreate('admin', $guard);
    $admin->givePermissionTo(Permission::findOrCreate('Update:Site', $guard));
    Role::findOrCreate('editor', $guard);
    Role::findOrCreate('developer', $guard);
    $custom = Role::findOrCreate('Newsletter writer', $guard);
    $custom->givePermissionTo(Permission::findOrCreate('View:Page', $guard));

    $wasAdmin = User::factory()->createOne();
    $wasAdmin->assignRole('admin');

    $wasEditor = User::factory()->createOne();
    $wasEditor->assignRole('editor');

    $wasDeveloperAndEditor = User::factory()->createOne();
    $wasDeveloperAndEditor->assignRole('developer', 'editor');

    $wasCustom = User::factory()->createOne();
    $wasCustom->assignRole('Newsletter writer');

    runThreeDefaultRolesMigration();

    expect(Role::query()->whereIn('name', ['admin', 'developer'])->exists())->toBeFalse()
        ->and(standaloneRoleNames($wasAdmin))->toBe(['administrator'])
        ->and(Role::findByName('administrator', $guard)->hasPermissionTo('Update:Site'))->toBeTrue()
        ->and(standaloneRoleNames($wasEditor))->toBe(['editor'])
        ->and(standaloneRoleNames($wasDeveloperAndEditor))->toBe(['editor'])
        ->and(DeveloperTools::switchedOnFor($wasDeveloperAndEditor->fresh()))->toBeTrue()
        ->and(DeveloperTools::switchedOnFor($wasEditor->fresh()))->toBeFalse()
        ->and(standaloneRoleNames($wasCustom))->toBe(['Newsletter writer'])
        ->and(Role::findByName('Newsletter writer', $guard)->permissions()->pluck('name')->all())->toBe(['View:Page']);
});

it('merges admin into an administrator role that already exists', function (): void {
    Role::findOrCreate('admin', 'web');
    Role::findOrCreate('administrator', 'web');
    $both = User::factory()->createOne();
    $both->assignRole('admin', 'administrator');

    $adminOnly = User::factory()->createOne();
    $adminOnly->assignRole('admin');

    runThreeDefaultRolesMigration();

    expect(Role::query()->where('name', 'admin')->exists())->toBeFalse()
        ->and(standaloneRoleNames($both))->toBe(['administrator'])
        ->and(standaloneRoleNames($adminOnly))->toBe(['administrator']);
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
