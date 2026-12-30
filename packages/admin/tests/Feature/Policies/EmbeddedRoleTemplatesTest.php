<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\Reports\AbstractReportPage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Policies\UserPolicy;
use Capell\Admin\Support\Permissions\AdminRoleTemplatePermissions;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\Install\GrantInstallUserAdminAccessAction;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\EmbeddedAbilityGate;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Filament\Panel;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pest\Expectation;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['capell.install.mode' => 'embedded']);
    $this->site = Site::factory()->createOne();
    $this->page = Page::factory()->for($this->site)->create();
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    config(['capell.install.mode' => 'standalone']);
});

function templateUser(?RoleTemplate $template, ?Site $site): User
{
    $user = User::factory()->createOne();

    if ($template instanceof RoleTemplate) {
        $site instanceof Site
            ? resolve(UserAccess::class)->assignOnSite($user, $site, $template->value)
            : resolve(UserAccess::class)->assignGlobally($user, $template->value);
    }

    return $user;
}

/** Someone with "Show developer tools" switched on: Administrator on every site plus the screens every site shares. */
function developerToolsUser(): User
{
    $user = templateUser(RoleTemplate::Administrator, null);
    $user->forceFill([DeveloperTools::COLUMN => true])->save();

    return $user;
}

function onPageSite(Site $site, Closure $check): mixed
{
    return PermissionTeamContext::run($site->getKey(), $check);
}

it('lets an author update a page but not publish or restore it', function (): void {
    $author = templateUser(RoleTemplate::Author, $this->site);

    onPageSite($this->site, fn (): Expectation => expect($author->can('viewAny', Page::class))->toBeTrue()
        ->and($author->can('update', $this->page))->toBeTrue()
        ->and($author->can('publish', $this->page))->toBeFalse()
        ->and($author->can('restore', $this->page))->toBeFalse()
        ->and($author->can('delete', $this->page))->toBeFalse());
});

it('lets an editor publish and restore a page but not change site settings', function (): void {
    $editor = templateUser(RoleTemplate::Editor, $this->site);

    onPageSite($this->site, fn (): Expectation => expect($editor->can('publish', $this->page))->toBeTrue()
        ->and($editor->can('restore', $this->page))->toBeTrue()
        ->and($editor->can('update', $this->site))->toBeFalse());
});

it('lets an administrator change its own site and not another, with Spatie teams off', function (): void {
    config(['permission.teams' => false]);
    $other = Site::factory()->createOne();
    $administrator = templateUser(RoleTemplate::Administrator, $this->site);

    onPageSite($this->site, fn (): Expectation => expect($administrator->can('update', $this->site))->toBeTrue()
        ->and($administrator->can('update', $other))->toBeFalse()
        ->and(CapellAbility::allows(ResourceEnum::Theme->permission('update')))->toBeFalse());
});

it('gives every role on a single site, without the screens every site shares', function (RoleTemplate $template): void {
    $user = User::factory()->createOne();

    resolve(UserAccess::class)->assignOnSite($user, $this->site, $template->value);

    expect(RoleAssignment::query()->where('assignable_id', (string) $user->getKey())->where('site_id', $this->site->getKey())->pluck('template')->all())
        ->toBe([$template])
        ->and(CapellAbility::allowsFor($user, ResourceEnum::Blueprint->permission('update')))->toBeFalse();
})->with(RoleTemplate::cases());

it('gives a template on one site nothing on another site', function (): void {
    $other = Site::factory()->createOne();
    $otherPage = Page::factory()->for($other)->create();
    $editor = templateUser(RoleTemplate::Editor, $this->site);

    onPageSite($other, fn (): Expectation => expect($editor->can('update', $otherPage))->toBeFalse()
        ->and($editor->can('viewAny', Page::class))->toBeFalse());
});

it('denies Capell resources to a user with no assignment, whatever host roles they hold', function (): void {
    $hostRole = Role::findOrCreate('host-content-manager', 'web');
    foreach (['ViewAny:Page', 'Update:Page', 'Publish:Page'] as $name) {
        $hostRole->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $user = templateUser(null, null);
    $user->assignRole($hostRole);

    onPageSite($this->site, fn (): Expectation => expect($user->can('viewAny', Page::class))->toBeFalse()
        ->and($user->can('update', $this->page))->toBeFalse()
        ->and($user->can('publish', $this->page))->toBeFalse());
});

it('answers Capell permission names through the Gate and leaves host abilities alone', function (): void {
    $gate = resolve(Gate::class);
    $gate->define('host.view-invoices', fn (User $user): bool => $user->email === 'owner@example.test');
    EmbeddedAbilityGate::register($gate);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $owner = User::factory()->createOne(['email' => 'owner@example.test']);
    // The host's own Media and Theme screens use the same permission names as Capell's.
    $hostRole = Role::findOrCreate('host-media-manager', 'web');
    $hostRole->givePermissionTo(Permission::findOrCreate(ResourceEnum::Media->permission('update'), 'web'));
    $hostRole->givePermissionTo(Permission::findOrCreate(ResourceEnum::Theme->permission('update'), 'web'));

    $owner->assignRole($hostRole);
    $editor = templateUser(RoleTemplate::Author, $this->site);
    $developer = developerToolsUser();

    onPageSite($this->site, function () use ($owner, $editor, $developer): void {
        expect($owner->can('host.view-invoices'))->toBeTrue()
            ->and($editor->can('host.view-invoices'))->toBeFalse()
            // The host's answer for its own permission names is unchanged, either way.
            ->and($owner->can(ResourceEnum::Media->permission('update')))->toBeTrue()
            ->and($editor->can(ResourceEnum::Media->permission('update')))->toBeFalse()
            ->and($developer->can(ResourceEnum::Theme->permission('update')))->toBeFalse()
            // Capell's own names are Capell's to answer.
            ->and($owner->can(CapellPermission::RevertActivityLog->name()))->toBeFalse()
            ->and($editor->can(CapellPermission::PublishPage->name()))->toBeFalse();

        $this->actingAs($owner);
        expect(CapellAbility::allows(ResourceEnum::Theme->permission('update')))->toBeFalse();

        $this->actingAs($developer);
        expect(CapellAbility::allows(ResourceEnum::Theme->permission('update')))->toBeTrue();
    });
});

it('writes no host role when panel access is granted', function (): void {
    $user = User::factory()->createOne();
    $roles = DB::table((string) config('permission.table_names.roles'))->count();

    GrantPanelAccessAction::run($user);

    expect(DB::table((string) config('permission.table_names.roles'))->count())->toBe($roles)
        ->and($user->roles()->count())->toBe(0);
});

it('resolves each template to permission names the admin policies check', function (): void {
    $templates = resolve(RoleTemplatePermissions::class);

    expect($templates->permissionsFor(RoleTemplate::Author))
        ->toContain(ResourceEnum::Page->permission('update'))
        ->not->toContain(CapellPermission::PublishPage->name())
        ->and($templates->permissionsFor(RoleTemplate::Editor))->toContain(CapellPermission::PublishPage->name())
        ->and($templates->permissionsFor(RoleTemplate::Administrator))->not->toContain(ResourceEnum::Blueprint->permission('update'))
        ->and($templates->developerToolPermissions())->toContain(ResourceEnum::Blueprint->permission('update'))
        ->and($templates->permissionsFor(RoleTemplate::Administrator))->not->toContain(ResourceEnum::Theme->permission('update'))
        ->and($templates->declaredPermissions())->toContain(CapellPermission::ImpersonateUsers->name())
        ->and($templates->declaredPermissions())->not->toContain(ResourceEnum::Page->permission('update'));
});

it('leaves the host role and permission tables byte-identical when the migrations run', function (): void {
    $tables = (array) config('permission.table_names');
    $snapshot = static function () use ($tables): array {
        $state = [];
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $key) {
            $table = (string) $tables[$key];
            $state[$table] = [
                'schema' => Schema::getColumns($table),
                'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
                'foreign_keys' => collect(Schema::getForeignKeys($table))->sortBy(static fn (array $key): string => (string) json_encode($key))->values()->all(),
                'rows' => hash('sha256', (string) json_encode(DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->sortBy(static fn (array $row): string => (string) json_encode($row))->values()->all())),
            ];
        }

        return $state;
    };

    $hostRole = Role::findOrCreate('host-editor', 'web');
    $hostRole->givePermissionTo(Permission::findOrCreate(ResourceEnum::Page->permission('update'), 'web'));
    User::factory()->createOne()->assignRole($hostRole);
    $before = $snapshot();

    // Every listed Capell migration that names the permission tables, as `migrate` would run them.
    $paths = [
        ...array_map(static fn (string $name): string => dirname(__DIR__, 4) . '/core/database/migrations/' . $name . '.php', CapellCore::getMigrations()),
        ...array_map(static fn (string $name): string => dirname(__DIR__, 3) . '/database/migrations/' . $name . '.php', CapellAdmin::getMigrations()),
    ];
    $touchingPermissions = array_filter($paths, static fn (string $path): bool => preg_match('/permission\.table_names|Spatie\\\\Permission/', (string) file_get_contents($path)) === 1);

    // No migration an embedded install runs names the host's permission tables: the role restrictions table
    // comes from a migration with no foreign key to roles. Any that appears later must leave them byte-identical.
    expect(array_map(basename(...), $touchingPermissions))->toBe([]);

    foreach ($touchingPermissions as $path) {
        // The test database already ran them once; run each again from its down step.
        $migration = require $path;
        $migration->down();
        $migration->up();
    }

    (require dirname(__DIR__, 4) . '/core/database/migrations/2026_12_08_000010_create_capell_role_assignments_table.php')->up();

    SyncCapellPermissionsAction::run();

    expect($snapshot())->toBe($before)
        ->and(Schema::hasTable('capell_role_assignments'))->toBeTrue();
});

it('gives the install user the Administrator role on every site, the developer tools and no host role', function (): void {
    $user = User::factory()->createOne();
    $hostRoleRows = DB::table((string) config('permission.table_names.roles'))->count();
    $reporter = new class implements ProgressReporter
    {
        /** @var list<string> */
        public array $lines = [];

        public function step(string $label): void {}

        public function report(string $line): void
        {
            $this->lines[] = $line;
        }

        public function error(string $line): void
        {
            $this->lines[] = $line;
        }
    };

    GrantInstallUserAdminAccessAction::run($user, $reporter);

    expect(RoleAssignment::query()->where('assignable_id', (string) $user->getKey())->whereNull('site_id')->pluck('template')->all())
        ->toBe([RoleTemplate::Administrator])
        ->and(DeveloperTools::switchedOnFor($user->fresh()))->toBeTrue()
        ->and(DB::table((string) config('permission.table_names.roles'))->count())->toBe($hostRoleRows)
        ->and($user->roles()->count())->toBe(0);

    onPageSite($this->site, fn (): Expectation => expect($user->can('update', $this->site))->toBeTrue());
});

it('adds no Roles screen or Shield plugin to the host panel', function (): void {
    $panel = Panel::make()->id('host-admin');
    $plugin = CapellAdminPlugin::make();
    new ReflectionMethod($plugin, 'registerPlugins')->invoke($plugin, $panel);

    expect($panel->getResources())->not->toContain(RoleResource::class)
        ->and($panel->hasPlugin('filament-shield'))->toBeFalse();
});

it('leaves the host permission migrations out of the lists only when embedded', function (): void {
    expect(array_intersect(InstallMode::HOST_PERMISSION_MIGRATIONS, [...CapellCore::getMigrations(), ...CapellAdmin::getMigrations()]))->toBe([]);

    config(['capell.install.mode' => 'standalone']);

    expect(array_values(array_intersect(InstallMode::HOST_PERMISSION_MIGRATIONS, [...CapellCore::getMigrations(), ...CapellAdmin::getMigrations()])))
        ->toBe(InstallMode::HOST_PERMISSION_MIGRATIONS);
});

it('lets only Capell roles open Capell pages whose permission names the host may also use', function (): void {
    $hostRole = Role::findOrCreate('host-settings-manager', 'web');
    $hostRole->givePermissionTo(Permission::findOrCreate('View:SettingsPage', 'web'));
    $hostRole->givePermissionTo(Permission::findOrCreate('View:SecurityPage', 'web'));

    $host = User::factory()->createOne();
    $host->assignRole($hostRole);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $developer = developerToolsUser();

    $this->actingAs($host);
    expect(SettingsPage::canAccess())->toBeFalse()
        ->and(SecurityPage::canAccess())->toBeFalse();

    $this->actingAs($developer);
    expect(SettingsPage::canAccess())->toBeTrue()
        ->and(SiteHealthPage::canAccess())->toBeTrue()
        ->and(SecurityPage::canAccess())->toBeTrue();
});

it('keeps the health screen and security from every site role', function (): void {
    $templates = new AdminRoleTemplatePermissions;

    foreach (RoleTemplate::cases() as $template) {
        expect($templates->permissionsFor($template))
            ->not->toContain('View:SiteHealthPage')
            ->not->toContain('View:SecurityPage');
    }

    $this->actingAs(templateUser(RoleTemplate::Author, $this->site));
    expect(SiteHealthPage::canAccess())->toBeFalse();
});

it('starts menus at Administrator: Author and Editor do not see them', function (): void {
    $templates = new AdminRoleTemplatePermissions;

    foreach ([RoleTemplate::Author, RoleTemplate::Editor] as $template) {
        expect($templates->permissionsFor($template))->not->toContain('ViewAny:Navigation')->not->toContain('View:Navigation');
    }

    expect($templates->permissionsFor(RoleTemplate::Administrator))->toContain('ViewAny:Navigation', 'View:Navigation', 'Update:Navigation');
});

it('opens Dashboard tools to Administrator, never to Author or Editor', function (): void {
    $templates = new AdminRoleTemplatePermissions;

    expect($templates->permissionsFor(RoleTemplate::Administrator))->toContain('View:DashboardToolsPage');

    foreach ([RoleTemplate::Author, RoleTemplate::Editor] as $template) {
        expect($templates->permissionsFor($template))->not->toContain('View:DashboardToolsPage');
    }

    $this->actingAs(templateUser(RoleTemplate::Administrator, $this->site));
    expect(onPageSite($this->site, fn (): bool => DashboardToolsPage::canAccess()))->toBeTrue();

    $this->actingAs(templateUser(RoleTemplate::Editor, $this->site));
    expect(onPageSite($this->site, fn (): bool => DashboardToolsPage::canAccess()))->toBeFalse();
});

it('opens security, upgrades and every report to someone with developer tools on and to no role alone', function (): void {
    $reportPages = array_map(static fn (ReportDefinitionData $report): string => $report->pageClass, CapellAdmin::getReports());

    expect($reportPages)->not->toBeEmpty();

    $this->actingAs(developerToolsUser());
    expect(SecurityPage::canAccess())->toBeTrue()
        ->and(SecurityPage::canManage())->toBeTrue()
        ->and(UpgradePage::canAccess())->toBeTrue()
        ->and(CapellAbility::allows(CapellPermission::RunUpgrades->name()))->toBeTrue()
        ->and(ReportsPage::canAccess())->toBeTrue();

    foreach ($reportPages as $reportPage) {
        expect(is_subclass_of($reportPage, AbstractReportPage::class) && $reportPage::canAccess())->toBeTrue();
    }

    $this->actingAs(templateUser(RoleTemplate::Administrator, null));
    expect(SecurityPage::canAccess())->toBeFalse()
        ->and(UpgradePage::canAccess())->toBeFalse()
        ->and(CapellAbility::allows(CapellPermission::RunUpgrades->name()))->toBeFalse()
        ->and(ReportsPage::canAccess())->toBeFalse();
});

it('counts the extensions and the upgrade right with developer tools on only for somebody who works on every site', function (CapellPermission $right): void {
    Site::factory()->createOne();
    $person = templateUser(RoleTemplate::Administrator, $this->site);
    $person->forceFill([DeveloperTools::COLUMN => true])->save();
    $this->actingAs($person);

    expect(onPageSite($this->site, fn (): bool => CapellAbility::allows($right->name())))->toBeFalse()
        ->and(UpgradePage::canAccess())->toBeTrue();

    resolve(UserAccess::class)->assignGlobally($person, RoleTemplate::Author->value);

    expect(onPageSite($this->site, fn (): bool => CapellAbility::allows($right->name())))->toBeTrue();
})->with([
    'extensions' => [CapellPermission::ManageExtensions],
    'upgrades' => [CapellPermission::RunUpgrades],
]);

it('refuses Capell policy abilities to a host super admin that a host hook lets through everything', function (): void {
    $gate = resolve(Gate::class);
    // A host hook that grants its own super admins everything, such as Shield's
    // intercept, registered by a package that boots before Capell.
    $gate->before(static fn (User $user): ?bool => $user->email === 'root@host.test' ? true : null);
    $gate->define('host.view-invoices', static fn (): bool => false);
    EmbeddedAbilityGate::register($gate);

    $root = User::factory()->createOne(['email' => 'root@host.test']);
    $editor = templateUser(RoleTemplate::Author, $this->site);

    onPageSite($this->site, fn (): Expectation => expect($root->can('update', $this->page))->toBeFalse()
        ->and($root->can('viewAny', Page::class))->toBeFalse()
        ->and($root->can('update', $this->site))->toBeFalse()
        // The host's own abilities still follow the host's hook.
        ->and($root->can('host.view-invoices'))->toBeTrue()
        ->and($editor->can('update', $this->page))->toBeTrue()
        ->and($editor->can('publish', $this->page))->toBeFalse());

    config(['capell.install.mode' => 'standalone']);

    expect($root->can('update', $this->page))->toBeTrue();
});

it('asks the agent tools about Capell permissions from the role store', function (): void {
    $hostRole = Role::findOrCreate('host-blueprint-viewer', 'web');
    $hostRole->givePermissionTo(Permission::findOrCreate(ResourceEnum::Blueprint->permission('view_any'), 'web'));

    $host = User::factory()->createOne();
    $host->assignRole($hostRole);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $developer = developerToolsUser();

    expect(CapellAbility::allowsFor($host, ResourceEnum::Blueprint->permission('view_any')))->toBeFalse()
        ->and(CapellAbility::allowsFor($developer, ResourceEnum::Blueprint->permission('view_any')))->toBeTrue();

    config(['capell.install.mode' => 'standalone']);

    expect(CapellAbility::allowsFor($host, ResourceEnum::Blueprint->permission('view_any')))->toBeTrue();
});

it('leaves the host deciding its own users when a host hook lets its super admin through everything', function (): void {
    $gate = resolve(Gate::class);
    $gate->before(static fn (User $user): ?bool => $user->email === 'root@host.test' ? true : null);
    EmbeddedAbilityGate::register($gate);

    $root = User::factory()->createOne(['email' => 'root@host.test']);
    $hostUser = User::factory()->createOne();

    // Capell lends the host's user model its UserPolicy, which reads only Capell roles.
    expect($gate->getPolicyFor($hostUser))->toBeInstanceOf(UserPolicy::class)
        ->and($root->can('update', $hostUser))->toBeTrue()
        ->and($root->can('viewAny', User::class))->toBeTrue();
});
