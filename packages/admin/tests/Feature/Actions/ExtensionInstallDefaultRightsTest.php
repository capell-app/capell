<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\DescribeExtensionAccessAction;
use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\CapellOwnedPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\DeclaredReportsPermissions;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Site;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    // Install times are whole seconds, and a test reads the clock more than once.
    Date::setTestNow(now());
    foreach (['author', 'editor', 'administrator'] as $name) {
        Role::findOrCreate($name, 'web');
    }
});

afterEach(function (): void {
    config(['capell.install.mode' => 'standalone']);
    keepExtensionRolesPerSite(false);
});

function keepExtensionRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

/**
 * The package names Editor and Administrator for one permission, and Administrator alone for the other.
 *
 * @return array<string, list<string>>
 */
function addReportsExtension(): array
{
    return addExtensionDeclaring('vendor/declared-reports', DeclaredReportsPermissions::class);
}

function putExtensionOnSite(string $name, string $permissions): PackageData
{
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $name,
        overrides: ['contributes' => [['type' => 'permission', 'class' => $permissions]]],
    ));
    CapellCore::registerManifestPackage($manifest);

    return CapellCore::getPackage($name);
}

/**
 * Installs one extension a minute after whatever came before, then runs the sync that follows an install.
 *
 * @return array<string, list<string>>
 */
function addExtensionDeclaring(string $name, string $permissions): array
{
    Date::setTestNow(now()->addMinute());
    $added = AddedExtensionsData::before([putExtensionOnSite($name, $permissions)]);
    CapellCore::forcePackageInstalled($name);

    return SyncAddedExtensionPermissionsAction::run($added);
}

/** @return list<string> */
function reportRightsOf(RoleContract $role): array
{
    return array_values(array_filter(
        $role->permissions()->orderBy('name')->pluck('name')->all(),
        static fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'fixture.'),
    ));
}

it('gives the default roles what an added extension declares for them, at once', function (bool $perSite): void {
    // Bug caught: an extension added in the admin gave Editors and Administrators nothing until the next upgrade.
    keepExtensionRolesPerSite($perSite);
    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports'])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe(['fixture.publish-reports', 'fixture.view-reports'])
        ->and(reportRightsOf(Role::findByName('author', 'web')))->toBe([]);
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('gives them when the extension is installed from the command line', function (): void {
    // The sync runs in a fresh process; here that process's work runs in this one, against the same database.
    FakeProcessFactory::bind()->push(onRun: static function (): void {
        Artisan::call('capell:admin-sync-permissions', ['--mode' => 'extension', '--added' => ['vendor/declared-reports:' . now()->getTimestamp()]]);
    });
    putExtensionOnSite('vendor/declared-reports', DeclaredReportsPermissions::class);

    artisanCommand('capell:extension-install', ['extension' => 'vendor/declared-reports'])->assertSuccessful();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports']);
});

it('never gives back a right an owner took away, when the extension is added again or upgraded', function (): void {
    addReportsExtension();
    Role::findByName('editor', 'web')->revokePermissionTo('fixture.view-reports');
    Role::findByName('administrator', 'web')->revokePermissionTo('fixture.publish-reports');

    addReportsExtension();
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe(['fixture.view-reports']);
});

it('gives nothing for an extension whose rights were given out before', function (): void {
    // Given out before each role grant was recorded, and Editor was made again since.
    foreach (['fixture.view-reports', 'fixture.publish-reports'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        DB::table(TableName::resolve('admin_permission_default_grants'))->insert([
            'package' => 'vendor/declared-reports', 'permission' => $permission, 'guard_name' => 'web', 'granted_at' => now()->subDay(),
        ]);
    }

    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe([]);
});

it('leaves a role of the owner alone, even one the extension names', function (): void {
    $own = Role::findOrCreate('content_lead', 'web');
    $named = Role::findOrCreate('reports-auditor', 'web');

    addReportsExtension();

    expect(reportRightsOf($own))->toBe([])->and(reportRightsOf($named))->toBe([]);
});

it('leaves a role alone that one site made under the name of a default role', function (): void {
    Role::findByName('editor', 'web')->delete();
    keepExtensionRolesPerSite(true);
    $forOneSite = Role::query()->create(['name' => 'editor', 'guard_name' => 'web', 'team_id' => Site::factory()->createOne()->getKey()]);
    $default = Role::query()->create(['name' => 'editor', 'guard_name' => 'web', 'team_id' => null]);

    addReportsExtension();

    expect(reportRightsOf($forOneSite))->toBe([])->and(reportRightsOf($default))->toBe(['fixture.view-reports']);
});

it('leaves the roles of a host application alone', function (): void {
    config(['capell.install.mode' => 'embedded']);

    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(Permission::query()->where('name', 'like', 'fixture.%')->exists())->toBeFalse();
});

it('gives out only what the added extension declares, and leaves the others on the site as they were', function (): void {
    // Another extension is on the site, and no record says what it gave out.
    putExtensionOnSite('vendor/author-writing', AuthorWritingPermissions::class);
    CapellCore::forcePackageInstalled('vendor/author-writing');
    Role::findByName('author', 'web')->givePermissionTo(Permission::findOrCreate('fixture.write-articles', 'web'));

    expect(addReportsExtension())->toBe(['vendor/declared-reports' => ['editor', 'administrator']])
        ->and(reportRightsOf(Role::findByName('author', 'web')))->toBe(['fixture.write-articles'])
        ->and(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports'])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe(['fixture.publish-reports', 'fixture.view-reports'])
        ->and(DB::table(TableName::resolve('admin_permission_default_grants'))->where('package', 'vendor/author-writing')->exists())->toBeFalse();
});

it('leaves a permission with the extension that had it when an added one declares it too', function (): void {
    putExtensionOnSite('vendor/author-writing', AuthorWritingPermissions::class);
    CapellCore::forcePackageInstalled('vendor/author-writing');

    expect(addExtensionDeclaring('vendor/also-writing', AuthorWritingPermissions::class))->toBe([])
        ->and(reportRightsOf(Role::findByName('author', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('editor', 'web')))->toBe([]);
});

it('records and gives nothing for an extension added again without a record', function (string $name, string $permissions, array $keys, ?string $held): void {
    foreach ($keys as $key) {
        Permission::findOrCreate($key, 'web');
    }

    if ($held !== null) {
        Role::findByName('author', 'web')->givePermissionTo($held);
    }

    expect(addExtensionDeclaring($name, $permissions))->toBe([]);

    // It is on record now, so no later sync gives it out either.
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('author', 'web')))->toBe($held === null ? [] : [$held]);
})->with([
    'one that names Administrator' => ['vendor/declared-reports', DeclaredReportsPermissions::class, ['fixture.view-reports', 'fixture.publish-reports'], null],
    'one Administrator follows Author in' => ['vendor/author-writing', AuthorWritingPermissions::class, ['fixture.write-articles'], 'fixture.write-articles'],
]);

it('gives a default role its permissions under the name this site gave it', function (): void {
    config(['capell.roles.editor' => 'redakteur']);
    $renamed = Role::findOrCreate('redakteur', 'web');

    expect(addReportsExtension())->toBe(['vendor/declared-reports' => ['editor', 'administrator']])
        ->and(reportRightsOf($renamed))->toBe(['fixture.view-reports'])
        // On this site "editor" is a role the owner made.
        ->and(reportRightsOf(Role::findByName('editor', 'web')))->toBe([]);
});

it('keeps the permissions Capell owns out of what an extension gives a role', function (PermissionSyncMode $mode): void {
    $log = Log::spy();
    $before = Role::findByName('author', 'web')->permissions()->pluck('name')->all();

    if ($mode === PermissionSyncMode::Extension) {
        addExtensionDeclaring('vendor/capell-owned', CapellOwnedPermissions::class);
    } else {
        putExtensionOnSite('vendor/capell-owned', CapellOwnedPermissions::class);
        CapellCore::forcePackageInstalled('vendor/capell-owned');
        SyncCapellPermissionsAction::run($mode);
    }

    $author = Role::findByName('author', 'web')->permissions()->pluck('name')->all();

    expect(array_values(array_diff($author, $before)))->toContain('fixture.own')
        ->not->toContain('Publish:Page')->not->toContain('Update:User')->not->toContain('*');
    $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => ($context['package'] ?? null) === 'vendor/capell-owned'
        && $context['permissions'] === ['Publish:Page', 'Update:User', '*']);
})->with([PermissionSyncMode::Extension, PermissionSyncMode::Upgrade, PermissionSyncMode::Install]);

it('lets a package of Capell name a permission Capell owns', function (): void {
    addExtensionDeclaring('capell-app/fixture-owned', CapellOwnedPermissions::class);

    expect(Role::findByName('author', 'web')->hasPermissionTo('Publish:Page', 'web'))->toBeTrue();
});

it('says who can use an added extension, and nothing when nobody gained anything', function (): void {
    $added = static fn (): array => ['--mode' => 'extension', '--added' => ['vendor/declared-reports:' . now()->getTimestamp()]];
    $name = putExtensionOnSite('vendor/declared-reports', DeclaredReportsPermissions::class)->getShortName();
    CapellCore::forcePackageInstalled('vendor/declared-reports');
    $sentence = 'Editors and Administrators can now use ' . $name . '.';

    artisanCommand('capell:admin-sync-permissions', $added())->expectsOutput($sentence)->assertSuccessful();
    artisanCommand('capell:admin-sync-permissions', $added())->doesntExpectOutputToContain('can now use')->assertSuccessful();

    expect(DescribeExtensionAccessAction::run(['vendor/declared-reports' => ['author', 'editor', 'administrator']]))
        ->toBe('Authors, Editors and Administrators can now use ' . $name . '.')
        ->and(DescribeExtensionAccessAction::run([]))->toBeNull();
});

it('gives the default roles their rights when an install that failed after making its permissions is tried again', function (): void {
    $package = putExtensionOnSite('vendor/declared-reports', DeclaredReportsPermissions::class);
    CapellCore::markPackageInstalling($package->name);
    Date::setTestNow(now()->addMinute());
    Permission::findOrCreate('fixture.view-reports', 'web');
    CapellCore::markPackageFailed($package->name, 'The last step failed.');

    Date::setTestNow(now()->addMinute());
    $added = AddedExtensionsData::before([$package]);
    CapellCore::markPackageInstalled($package->name);
    SyncAddedExtensionPermissionsAction::run($added);

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports']);
});

it('never gives back a right an owner took away when an extension that was on the site fails to install again', function (): void {
    addReportsExtension();
    CapellCore::markPackageInstalled('vendor/declared-reports');
    Role::findByName('editor', 'web')->revokePermissionTo('fixture.view-reports');
    Date::setTestNow(now()->addMinute());
    CapellCore::markPackageInstalling('vendor/declared-reports');
    CapellCore::markPackageFailed('vendor/declared-reports', 'The last step failed.');

    Date::setTestNow(now()->addMinute());
    $added = AddedExtensionsData::before([CapellCore::getPackage('vendor/declared-reports')]);
    CapellCore::markPackageInstalled('vendor/declared-reports');
    DB::table(TableName::resolve('admin_permission_default_grants'))->delete();
    SyncAddedExtensionPermissionsAction::run($added);

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([]);
});

it('starts a stopped install at the moment it was recorded, and names the members a bundle brings', function (): void {
    $pending = putExtensionOnSite('vendor/declared-reports', DeclaredReportsPermissions::class);
    CapellExtension::query()->create([
        'composer_name' => $pending->name, 'name' => 'Reports', 'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now()->subHour(), 'metadata' => [ExtensionLifecycleRepository::ACTIVATION_PENDING_KEY => true],
    ]);
    CapellCore::clearExtensionCache();

    expect(AddedExtensionsData::before([$pending])->startedAt)->toBe([$pending->name => now()->subHour()->getTimestamp()]);

    putExtensionOnSite('vendor/author-writing', AuthorWritingPermissions::class);
    CapellCore::registerPackage('vendor/on-site');
    CapellCore::forcePackageInstalled('vendor/on-site');
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/bundle',
        overrides: ['kind' => 'bundle', 'dependencies' => ['requires' => ['vendor/author-writing', 'vendor/on-site']]],
    )));

    expect(array_keys(AddedExtensionsData::before([CapellCore::getPackage('vendor/bundle')])->startedAt))->toBe(['vendor/bundle', 'vendor/author-writing']);
});
