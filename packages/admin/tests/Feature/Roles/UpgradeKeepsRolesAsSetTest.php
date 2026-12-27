<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Admin\Actions\Shield\LogRolePermissionChangesAction;
use Capell\Admin\Actions\Shield\ResetRoleToDefaultPermissionsAction;
use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Data\Shield\RolePermissionChangeSetData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Support\Upgrade\RefreshAdminPanelUpgradeTask;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\DeclaredReportsPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\OrdersPermissions;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/**
 * A site from before Capell noted what it gave: two sites, the default roles, and extensions whose rights no role
 * was given yet. Everything was made two years ago, and the log goes back to that day.
 */
beforeEach(function (): void {
    // Shield's own settings, as on a site that has not published Capell's: no tab for custom permissions.
    config(['auth.providers.users.model' => Person::class, 'filament-shield.panel_user.enabled' => true, 'filament-shield.shield_resource.tabs.custom_permissions' => false, 'filament-shield.custom_permissions' => []]);
    $this->sites = [Site::factory()->createOne(['name' => 'Alpha']), Site::factory()->createOne(['name' => 'Beta'])];
    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);

    foreach (['vendor/author-writing' => AuthorWritingPermissions::class, 'vendor/declared-reports' => DeclaredReportsPermissions::class, 'vendor/orders' => OrdersPermissions::class] as $name => $class) {
        $manifest = CapellManifestData::fromArray(capellManifestV3Array(name: $name, overrides: ['contributes' => [['type' => 'permission', 'class' => $class]]]));
        CapellCore::registerManifestPackage($manifest);
        CapellCore::forcePackageInstalled($manifest->name);
    }

    foreach (['fixture.write-articles', 'fixture.view-reports', 'fixture.publish-reports', 'Update:Order', 'ViewAny:Order', 'Approve:Order', 'acme.orders.approve', 'EditContent:Layout', 'capell-html-cache.clear'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    DB::table(TableName::resolve('admin_permission_default_grants'))->delete();
    DB::table(TableName::resolve('admin_permission_default_role_grants'))->delete();
    Role::query()->update(['created_at' => now()->subYears(2)]);
    Permission::query()->update(['created_at' => now()->subYears(2)]);
    logStartsWith(id: 1, at: now()->subYears(2));
});

afterEach(function (): void {
    auth()->logout();
    rolesKeptPerSite(false);
});

dataset('role storage on upgrade', ['roles shared by every site' => false, 'roles per site' => true]);

function rolesKeptPerSite(bool $perSite, ?Site $site = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $site?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

function logStartsWith(int $id, mixed $at): void
{
    Activity::query()->delete();
    DB::table((new Activity)->getTable())->insert(['id' => $id, 'log_name' => 'default', 'description' => 'created', 'created_at' => $at, 'updated_at' => $at]);
}

/** What the Roles screen does when an owner ticks or unticks one permission and saves. */
function changeOnRolesScreen(string $roleName, string $permission, bool $holds): void
{
    $role = Role::findByName($roleName, 'web');
    $before = $role->permissions()->pluck('name')->all();
    // Whatever the role held that day, the log names this permission as the one that changed.
    $before = $holds ? array_diff($before, [$permission]) : [...array_diff($before, [$permission]), $permission];

    $after = $holds ? [...$before, $permission] : array_diff($before, [$permission]);
    $holds ? $role->givePermissionTo($permission) : $role->revokePermissionTo($permission);
    LogRolePermissionChangesAction::run($role, new RolePermissionChangeSetData(
        before: array_values($before),
        after: array_values($after),
        added: $holds ? [$permission] : [],
        removed: $holds ? [] : [$permission],
        unchanged: [],
    ));
}

function upgradeKeepingRoles(): void
{
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

function roleMay(string $role, string $permission): bool
{
    return Role::findByName($role, 'web')->hasPermissionTo($permission, 'web');
}

/** Somebody who has this role on Alpha and nothing on Beta. */
function personOnAlphaAs(string $role): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    GrantPanelAccessAction::run($person);
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('name', $role)->whereNull('team_id')->firstOrFail()->getKey(),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => $role === 'super_admin' ? null : test()->sites[0]->getKey(),
    ]);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return Person::query()->whereKey($person->getKey())->firstOrFail();
}

it('leaves away what an owner took from a role, and gives the other roles theirs', function (string $role, string $permission, array $others, bool $perSite): void {
    changeOnRolesScreen($role, $permission, holds: false);

    foreach ($others as $other) {
        Role::findByName($other, 'web')->revokePermissionTo($permission);
    }

    upgradeKeepingRoles();
    upgradeKeepingRoles();

    rolesKeptPerSite($perSite);
    [$alpha, $beta] = $this->sites;
    $without = personOnAlphaAs($role);
    expect(roleMay($role, $permission))->toBeFalse()
        ->and($without->hasPermissionForSite($alpha, $permission))->toBeFalse()
        ->and($without->hasPermissionForSite($beta, $permission))->toBeFalse();

    foreach ($others as $other) {
        $with = personOnAlphaAs($other);
        expect($with->hasPermissionForSite($alpha, $permission))->toBeTrue($other)
            ->and($with->hasPermissionForSite($beta, $permission))->toBeFalse($other);
    }

    expect(roleMay('super_admin', $permission))->toBeTrue();
})->with([
    'an extension, Author' => ['author', 'Update:Order', ['editor', 'administrator']],
    'an extension, Editor' => ['editor', 'Update:Order', ['author', 'administrator']],
    'an extension, Administrator by name' => ['administrator', 'ViewAny:Order', ['editor']],
    'an extension, Administrator through Editor' => ['administrator', 'Update:Order', ['author', 'editor']],
    'Capell, Editor' => ['editor', 'ViewAny:PageUrl', []],
    'Capell, Editor, page addresses' => ['editor', 'Update:PageUrl', []],
    'Capell, Administrator' => ['administrator', 'View:DashboardToolsPage', []],
    'Capell, Administrator through Editor' => ['administrator', 'ViewAny:PageUrl', ['editor']],
])->with('role storage on upgrade');

/** The entry release 1.0.91 wrote when its Roles screen was saved without "View Any" for redirects, copied from such a site. */
it('reads the entry an earlier release wrote, and gives back what its screen dropped without a tick box', function (bool $hadTickBox, array $settings): void {
    config($settings);

    $kept = ['Create:Media', 'Create:Page', 'Create:PageUrl', 'Update:Media', 'Update:Page', 'Update:PageUrl', 'View:Media', 'View:Navigation', 'View:Page', 'View:PageUrl', 'ViewAny:Media', 'ViewAny:Navigation', 'ViewAny:Page'];
    $editor = Role::findByName('editor', 'web');
    $editor->revokePermissionTo('ViewAny:PageUrl');
    $editor->revokePermissionTo('page.rollback');

    $entry = [
        'log_name' => 'default',
        'description' => '0 added, 2 removed',
        'subject_type' => Role::class,
        'subject_id' => $editor->getKey(),
        'event' => 'updated',
        'causer_type' => 'User',
        'causer_id' => 1,
        'attribute_changes' => '[]',
        'properties' => json_encode(['old' => ['permissions' => [...$kept, 'ViewAny:PageUrl', 'page.rollback']], 'attributes' => ['permissions' => $kept]], JSON_THROW_ON_ERROR),
        'created_at' => now()->subYear(),
        'updated_at' => now()->subYear(),
    ];
    $table = (new Activity)->getTable();
    DB::table($table)->insert(array_intersect_key($entry, array_flip(Schema::getColumnListing($table))));

    upgradeKeepingRoles();
    $this->actingAs(personOnAlphaAs('editor'));

    expect(roleMay('editor', 'ViewAny:PageUrl'))->toBeFalse()
        ->and(roleMay('editor', 'page.rollback'))->toBe(! $hadTickBox)
        ->and(roleMay('editor', 'Create:PageUrl'))->toBeTrue()
        ->and(roleMay('administrator', 'ViewAny:PageUrl'))->toBeTrue()
        ->and(auth()->user()?->can('ViewAny:PageUrl'))->toBeFalse();
})->with([
    'as Capell set the screen up' => [false, []],
    // The box was for `PageRollback`, so nobody could take this one away.
    'on a site that published the settings of Capell' => [false, ['filament-shield.shield_resource.tabs.custom_permissions' => true, 'filament-shield.custom_permissions' => ['page.rollback', 'Publish:Page']]],
    'on a site that showed it under its own name' => [true, ['filament-shield.shield_resource.tabs.custom_permissions' => true, 'filament-shield.permissions.format_custom_permission_keys' => false, 'filament-shield.custom_permissions' => ['page.rollback' => 'Roll back']]],
]);

it('gives back what the earlier screen dropped without a tick box', function (string $role, string $permission): void {
    changeOnRolesScreen($role, $permission, holds: false);

    upgradeKeepingRoles();

    expect(roleMay($role, $permission))->toBeTrue()
        ->and(roleMay('author', $permission))->toBeFalse()
        ->and(personOnAlphaAs($role)->can($permission))->toBeTrue()
        ->and(personOnAlphaAs('author')->can($permission))->toBeFalse();
})->with([
    ['editor', 'page.rollback'],
    ['administrator', 'page.rollback'],
    ['administrator', 'UpdateOwn:Site'],
    ['administrator', 'ManagePermissions:Site'],
    ['administrator', 'ManageRestrictions:Page'],
    ['editor', 'EditContent:Layout'],
    ['editor', 'capell-html-cache.clear'],
    ['administrator', 'capell-html-cache.clear'],
    ['editor', 'Approve:Order'],
    ['administrator', 'Approve:Order'],
    ['editor', 'acme.orders.approve'],
    ['administrator', 'acme.orders.approve'],
]);

it('leaves away what a site had a tick box for in its own settings', function (string $permission, array $settings): void {
    config($settings);
    changeOnRolesScreen('editor', $permission, holds: false);

    upgradeKeepingRoles();

    expect(roleMay('editor', $permission))->toBeFalse()
        ->and(roleMay('administrator', $permission))->toBeTrue();
})->with([
    'a custom permission by name' => ['acme.orders.approve', ['filament-shield.shield_resource.tabs.custom_permissions' => true, 'filament-shield.permissions.format_custom_permission_keys' => false, 'filament-shield.custom_permissions' => ['acme.orders.approve']]],
    'a custom permission with a label' => ['Approve:Order', ['filament-shield.shield_resource.tabs.custom_permissions' => true, 'filament-shield.custom_permissions' => ['Approve:Order' => 'Approve orders']]],
    'an action on every resource' => ['Approve:Order', ['filament-shield.policies.methods' => ['viewAny', 'approve']]],
    'an action on one resource' => ['Approve:Order', ['filament-shield.resources.manage' => [RedirectResource::class => ['approve']]]],
]);

it('keeps roles as they are set, with older libraries too', function (string $permission, bool $named): void {
    // Before 4.3 Shield wrote every custom name in the case of the site, whatever the settings say.
    FilamentShield::swap(new class extends BezhanSalleh\FilamentShield\FilamentShield
    {
        /** @return array<string, string> */
        #[Override]
        public function transformCustomPermissions(bool $localized = false): array
        {
            return collect((array) config('filament-shield.custom_permissions'))
                ->mapWithKeys(fn (string $label, int|string $key): array => [Str::studly(is_int($key) ? $label : $key) => $label])
                ->all();
        }
    });
    config(['filament-shield.shield_resource.tabs.custom_permissions' => true, 'filament-shield.permissions.format_custom_permission_keys' => ! $named, 'filament-shield.custom_permissions' => [$permission]]);
    changeOnRolesScreen('editor', $permission, holds: false);

    upgradeKeepingRoles();

    expect(roleMay('editor', $permission))->toBe(! $named)
        ->and(roleMay('administrator', $permission))->toBeTrue();
})->with(['page.rollback', 'acme.orders.approve'])->with(['shown under its own name' => true, 'shown under another name' => false]);

it('gives back what the screen dropped of an extension whose permissions were noted already', function (string $permission, bool $logged, bool $given): void {
    DB::table(TableName::resolve('admin_permission_default_grants'))->insert(['package' => 'vendor/orders', 'permission' => $permission, 'guard_name' => 'web', 'granted_at' => now()->subYear()]);

    if ($logged) {
        changeOnRolesScreen('editor', $permission, holds: false);
    }

    upgradeKeepingRoles();
    expect(roleMay('editor', $permission))->toBe($given);

    // Given back once: what is taken away in code after that stays away.
    Role::findByName('editor', 'web')->revokePermissionTo($permission);
    upgradeKeepingRoles();
    expect(roleMay('editor', $permission))->toBeFalse();
})->with([
    'dropped without a tick box' => ['EditContent:Layout', true, true],
    'taken away with a tick box' => ['Update:Order', true, false],
    'missing without a word in the log' => ['EditContent:Layout', false, false],
]);

it('gives back a custom permission the site named but did not show', function (): void {
    config(['filament-shield.shield_resource.tabs.custom_permissions' => false, 'filament-shield.custom_permissions' => ['acme.orders.approve']]);
    changeOnRolesScreen('editor', 'acme.orders.approve', holds: false);

    upgradeKeepingRoles();

    expect(roleMay('editor', 'acme.orders.approve'))->toBeTrue();
});

it('opens the screen for the roles that hold the right', function (bool $taken): void {
    if ($taken) {
        changeOnRolesScreen('administrator', 'View:DashboardToolsPage', holds: false);
    } else {
        Role::findByName('administrator', 'web')->revokePermissionTo('View:DashboardToolsPage');
    }

    upgradeKeepingRoles();

    foreach (['author' => false, 'editor' => false, 'administrator' => ! $taken, 'super_admin' => true] as $role => $opens) {
        $this->actingAs(personOnAlphaAs($role));
        $status = $this->get(PageEnum::DashboardTools->value::getUrl(['site' => $this->sites[0]->getKey()]))->baseResponse->getStatusCode();
        expect($status)->toBe($opens ? 200 : 403, $role);
    }
})->with(['taken away' => true, 'never given' => false]);

it('goes by the last change on the Roles screen', function (string $permission): void {
    changeOnRolesScreen('editor', $permission, holds: false);
    changeOnRolesScreen('editor', $permission, holds: true);
    // Lost without anybody deciding it, for example by restoring a table.
    Role::findByName('editor', 'web')->revokePermissionTo($permission);

    upgradeKeepingRoles();

    expect(roleMay('editor', $permission))->toBeTrue();
})->with(['Update:Order', 'ViewAny:PageUrl']);

it('gives a role nothing the site had already where the log does not say why', function (string $role, string $permission, string $log): void {
    Role::findByName($role, 'web')->revokePermissionTo($permission);

    match ($log) {
        'cleared' => Activity::query()->delete(),
        'cleared in part' => logStartsWith(id: 5000, at: now()->subMonth()),
        'emptied, and counting from one again' => logStartsWith(id: 1, at: now()->subMonth()),
        default => config(['activitylog.enabled' => false]),
    };

    upgradeKeepingRoles();
    expect(roleMay($role, $permission))->toBeFalse();
})->with([
    ['editor', 'fixture.write-articles'],
    ['administrator', 'fixture.view-reports'],
    ['editor', 'page.rollback'],
    ['administrator', 'page.rollback'],
])->with(['cleared', 'cleared in part', 'emptied, and counting from one again', 'switched off']);

it('gives a right that is new to the site even where the log was cleared', function (string $permission): void {
    Role::findByName('editor', 'web')->revokePermissionTo($permission);
    Permission::findByName($permission, 'web')->forceFill(['created_at' => now()])->save();
    logStartsWith(id: 5000, at: now()->subMonth());

    upgradeKeepingRoles();

    expect(roleMay('editor', $permission))->toBeTrue()
        ->and(roleMay('administrator', $permission))->toBeTrue();
})->with(['fixture.write-articles', 'page.rollback']);

it('gives a role its defaults where the log goes back to the first day', function (int $firstEntry): void {
    logStartsWith(id: $firstEntry, at: now()->subYears(2)->addMinutes(5));

    upgradeKeepingRoles();

    expect(roleMay('editor', 'fixture.write-articles'))->toBeTrue()
        ->and(roleMay('author', 'fixture.write-articles'))->toBeTrue()
        ->and(roleMay('administrator', 'fixture.write-articles'))->toBeTrue();
})->with(['with its first entry' => 1, 'on a server that counts from another number' => 3]);

it('gives a default of Capell once, also when it was taken away in code', function (string $role, string $permission, bool $newInstall): void {
    $newInstall ? SyncCapellPermissionsAction::run(PermissionSyncMode::Install) : upgradeKeepingRoles();
    expect(roleMay($role, $permission))->toBeTrue();
    Role::findByName($role, 'web')->revokePermissionTo($permission);

    upgradeKeepingRoles();
    expect(roleMay($role, $permission))->toBeFalse();

    // The button on the role's page still sets it back.
    ResetRoleToDefaultPermissionsAction::run(Role::findByName($role, 'web'));
    upgradeKeepingRoles();
    expect(roleMay($role, $permission))->toBeTrue();
})->with([['editor', 'page.rollback'], ['administrator', 'ManagePermissions:Site']])->with(['since an upgrade' => false, 'since the install' => true]);

it('gives each default role its own permission again after the site lost it', function (string $role, string $permission): void {
    upgradeKeepingRoles();
    changeOnRolesScreen('editor', 'ViewAny:PageUrl', holds: false);
    Permission::query()->whereIn('name', [$permission, 'ViewAny:PageUrl'])->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    // As capell:upgrade does it: Shield makes the permissions of screens anew before Capell looks at the roles.
    $upgrade = static function (): void {
        resolve(RefreshAdminPanelUpgradeTask::class)->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []));
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    };
    $kept = static fn (): array => [
        DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->map(fn (object $row): array => (array) $row)->all(),
        DB::table(TableName::resolve('admin_permission_default_role_grants'))->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        Activity::query()->count(),
    ];
    $upgrade();

    expect(roleMay($role, $permission))->toBeTrue()
        ->and(roleMay('author', $permission))->toBeFalse()
        ->and(roleMay('super_admin', $permission))->toBeTrue()
        // What the owner took away on the Roles screen stays away.
        ->and(roleMay('editor', 'ViewAny:PageUrl'))->toBeFalse();

    // Given once: the next upgrade changes no role, no note and nothing in the log.
    $afterFirst = $kept();
    $upgrade();
    expect($kept())->toBe($afterFirst);

    // And what is taken away after that stays away.
    Role::findByName($role, 'web')->revokePermissionTo($permission);
    $upgrade();
    expect(roleMay($role, $permission))->toBeFalse();
})->with([
    'Editor' => ['editor', 'page.rollback'],
    'Administrator' => ['administrator', 'ManagePermissions:Site'],
    'Administrator, made by Shield' => ['administrator', 'Delete:PageUrl'],
]);

it('leaves away what was taken from a role when the site loses the permission and the log cannot tell', function (string $role, string $permission, bool $logOn): void {
    config(['activitylog.enabled' => $logOn]);
    $logOn ? changeOnRolesScreen($role, $permission, holds: false) : Role::findByName($role, 'web')->revokePermissionTo($permission);
    upgradeKeepingRoles();
    expect(roleMay($role, $permission))->toBeFalse();

    if ($logOn) {
        logStartsWith(id: 5000, at: now()->subMonth());
    }

    Permission::query()->where('name', $permission)->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    upgradeKeepingRoles();
    upgradeKeepingRoles();

    expect(roleMay($role, $permission))->toBeFalse()
        ->and(roleMay('super_admin', $permission))->toBeTrue();
})->with([['editor', 'ViewAny:PageUrl'], ['administrator', 'View:DashboardToolsPage']])->with(['log cleared since' => true, 'log switched off' => false]);

it('keeps the note of an extension for a permission Capell gives no default role', function (): void {
    $note = ['permission' => 'page.export', 'guard_name' => 'web', 'role_name' => 'editor'];
    $table = TableName::resolve('admin_permission_default_role_grants');
    DB::table($table)->insert([...$note, 'granted_at' => now()]);
    Permission::query()->where('name', 'page.export')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    upgradeKeepingRoles();

    expect(DB::table($table)->where($note)->exists())->toBeTrue();
});

it('leaves away what an owner took when the extension is added again', function (): void {
    changeOnRolesScreen('editor', 'Update:Order', holds: false);
    // Removed together with its data, so its permission is made anew.
    Permission::query()->where('name', 'Update:Order')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    SyncAddedExtensionPermissionsAction::run(new AddedExtensionsData(['vendor/orders' => now()->subMinute()->getTimestamp()]));

    expect(roleMay('editor', 'Update:Order'))->toBeFalse()
        ->and(roleMay('author', 'Update:Order'))->toBeTrue();
});
