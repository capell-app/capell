<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Policies\UserPolicy;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class]);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    // Named after the host's User model, so given here by name: without them every check below refuses.
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny', 'ForceDelete', 'ForceDeleteAny'] as $ability) {
        Role::findByName(RolePreset::Administrator->roleName())->givePermissionTo(Permission::findOrCreate($ability . ':User', 'web'));
    }

    $this->site = Site::factory()->createOne();
    $this->otherSite = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    siteReachRoles(perSite: false);
    config(['capell.install.mode' => 'standalone']);
});

/** Switches Spatie's per-site roles on or off, with one site selected. */
function siteReachRoles(bool $perSite, ?Site $selected = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $selected?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

function siteReachPerson(): Person
{
    return Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
}

function siteReachSuperAdmin(): Person
{
    $person = siteReachPerson();
    $person->assignGlobalRole('super_admin');

    return $person;
}

/** @param array<int, Site> $sites */
function siteReachPersonOn(array $sites, RolePreset $role): Person
{
    $person = siteReachPerson();

    GrantUserSiteAccessAction::run(siteReachSuperAdmin(), $person, array_map(
        static fn (Site $site): array => ['site_id' => (int) $site->getKey(), 'role_ids' => [(int) InviteUserAction::roleFor($role)->getKey()]],
        $sites,
    ));

    return Person::query()->whereKey($person->getKey())->firstOrFail();
}

/** @return array{update: bool, delete: bool, forceDelete: bool} */
function siteReachDecisions(Person|User $actor, Person|User $person): array
{
    $gate = Gate::forUser($actor);

    return [
        'update' => $gate->allows('update', $person),
        'delete' => $gate->allows('delete', $person),
        'forceDelete' => $gate->allows('forceDelete', $person),
    ];
}

it('checks every site a person works on before their account can be changed', function (bool $perSite, RolePreset $role): void {
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);
    $shared = siteReachPersonOn([$this->site, $this->otherSite], $role);
    $own = siteReachPersonOn([$this->site], $role);
    siteReachRoles($perSite, $this->site);

    expect(Gate::getPolicyFor($shared))->toBeInstanceOf(UserPolicy::class)
        ->and(siteReachDecisions($administrator, $shared))->toBe(['update' => false, 'delete' => false, 'forceDelete' => false])
        ->and(siteReachDecisions($administrator, $own))->toBe(['update' => true, 'delete' => true, 'forceDelete' => true])
        ->and(UserAccountActionGuard::canManage($administrator, $shared))->toBeFalse()
        ->and(UserAccountActionGuard::canManage($administrator, $own))->toBeTrue()
        // The account stays visible to the site it works on.
        ->and(Gate::forUser($administrator)->allows('view', $shared))->toBeTrue();
})->with([
    'roles shared by every site' => false,
    'roles per site' => true,
])->with([RolePreset::Editor, RolePreset::Administrator]);

it('lets an administrator of every one of those sites change the account', function (bool $perSite): void {
    $administrator = siteReachPersonOn([$this->site, $this->otherSite], RolePreset::Administrator);
    $shared = siteReachPersonOn([$this->site, $this->otherSite], RolePreset::Editor);
    siteReachRoles($perSite, $this->site);

    expect(siteReachDecisions($administrator, $shared))->toBe(['update' => true, 'delete' => true, 'forceDelete' => true]);
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('lets a super admin change an account on any site', function (bool $perSite): void {
    $superAdmin = siteReachSuperAdmin();
    $shared = siteReachPersonOn([$this->site, $this->otherSite], RolePreset::Administrator);
    siteReachRoles($perSite);

    test()->actingAs($superAdmin);

    expect(siteReachDecisions($superAdmin, $shared))->toBe(['update' => true, 'delete' => true, 'forceDelete' => true]);

    Livewire::test(EditUser::class, ['record' => $shared->getKey()])
        ->fillForm(['email' => 'changed@example.test'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shared->refresh()->getAttribute('email'))->toBe('changed@example.test');
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('opens the edit page only for people whose every site the administrator runs', function (bool $perSite): void {
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);
    $shared = siteReachPersonOn([$this->site, $this->otherSite], RolePreset::Editor);
    $own = siteReachPersonOn([$this->site], RolePreset::Editor);
    $before = $shared->only(['email', 'password']);
    siteReachRoles($perSite, $this->site);
    test()->actingAs($administrator);

    Livewire::test(EditUser::class, ['record' => $shared->getKey()])->assertForbidden();

    expect(Person::query()->findOrFail($shared->getKey())->only(['email', 'password']))->toBe($before);

    Livewire::test(EditUser::class, ['record' => $own->getKey()])
        ->fillForm(['email' => 'changed@example.test', 'password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'])
        ->call('save')
        ->assertHasNoFormErrors();

    $own->refresh();

    expect($own->getAttribute('email'))->toBe('changed@example.test')
        ->and(Hash::check('a-long-new-password', (string) $own->getAttribute('password')))->toBeTrue();
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('checks again when the edit page is saved', function (): void {
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);
    $person = siteReachPersonOn([$this->site], RolePreset::Editor);
    $email = $person->getAttribute('email');
    test()->actingAs($administrator);

    $page = Livewire::test(EditUser::class, ['record' => $person->getKey()])->fillForm(['email' => 'changed@example.test']);

    // Someone else gives the person a second site while the page is open.
    GrantUserSiteAccessAction::run(siteReachSuperAdmin(), $person, [['site_id' => (int) $this->otherSite->getKey(), 'role_ids' => [(int) InviteUserAction::roleFor(RolePreset::Editor)->getKey()]]]);

    $page->call('save')->assertForbidden();

    expect($person->refresh()->getAttribute('email'))->toBe($email);
});

it('leaves people who also work elsewhere out of a bulk delete', function (bool $perSite): void {
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);
    $shared = siteReachPersonOn([$this->site, $this->otherSite], RolePreset::Editor);
    $own = siteReachPersonOn([$this->site], RolePreset::Editor);
    siteReachRoles($perSite, $this->site);
    test()->actingAs($administrator);

    Livewire::test(ListUsers::class)->callTableBulkAction('delete', [$shared->getKey(), $own->getKey()]);

    expect(Person::query()->whereKey($shared->getKey())->exists())->toBeTrue()
        ->and(Person::query()->whereKey($own->getKey())->exists())->toBeFalse();
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('checks every site of a person in an embedded install', function (): void {
    config(['capell.install.mode' => 'embedded', 'auth.providers.users.model' => User::class]);
    $access = resolve(UserAccess::class);
    [$administrator, $everySiteAdministrator, $shared, $own] = User::factory()->count(4)->create()->all();
    $access->assignOnSite($administrator, $this->site, RoleTemplate::Administrator->value);
    $access->assignGlobally($everySiteAdministrator, RoleTemplate::Administrator->value);
    $access->assignOnSite($own, $this->site, RoleTemplate::Editor->value);

    foreach ([$this->site, $this->otherSite] as $site) {
        $access->assignOnSite($shared, $site, RoleTemplate::Editor->value);
    }

    PermissionTeamContext::run($this->site->getKey(), function () use ($administrator, $everySiteAdministrator, $shared, $own): void {
        expect(Gate::forUser($administrator)->allows('update', $shared))->toBeFalse()
            ->and(Gate::forUser($administrator)->allows('update', $own))->toBeTrue()
            ->and(Gate::forUser($everySiteAdministrator)->allows('update', $shared))->toBeTrue();
    });
});

it('gives roles only on sites the person giving them works on', function (bool $perSite): void {
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);
    $person = siteReachPersonOn([$this->site], RolePreset::Editor);
    siteReachRoles($perSite, $this->site);
    $grant = static function (Site $site, Person $to) use ($administrator): void {
        GrantUserSiteAccessAction::run($administrator, $to, [
            ['site_id' => (int) $site->getKey(), 'role_ids' => [(int) InviteUserAction::roleFor(RolePreset::Author)->getKey()]],
        ]);
    };

    foreach ([$person, $administrator] as $to) {
        expect(fn () => $grant($this->otherSite, $to))->toThrow(AuthorizationException::class)
            ->and(SiteAccess::forActor($to, acrossAssignedSites: true)->allowedSiteIds())->toBe([(int) $this->site->getKey()]);
    }

    $grant($this->site, $person);

    expect($person->getRolesForSite($this->site)->pluck('name')->sort()->values()->all())
        ->toBe([RolePreset::Author->roleName(), RolePreset::Editor->roleName()]);
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('decides each site on whether the person works there', function (string $ability, string $permission): void {
    Role::findByName(RolePreset::Administrator->roleName())->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    $administrator = siteReachPersonOn([$this->site], RolePreset::Administrator);

    expect(Gate::forUser($administrator)->allows($ability, $this->site))->toBeTrue()
        ->and(Gate::forUser($administrator)->allows($ability, $this->otherSite))->toBeFalse();
})->with([
    ['view', 'ViewAny:Site'],
    ['update', 'Update:Site'],
    ['delete', 'Delete:Site'],
    ['restore', 'Restore:Site'],
    ['forceDelete', 'ForceDelete:Site'],
    ['managePermissions', 'ManagePermissions:Site'],
]);
