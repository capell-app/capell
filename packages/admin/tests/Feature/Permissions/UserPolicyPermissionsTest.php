<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\GrantAdministratorPackageDefaultsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Shield\ResetRoleToDefaultPermissionsAction;
use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Policies\UserPolicy;
use Capell\Admin\Support\Impersonation\ImpersonationCeiling;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\Users\OutrankingRoles;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Fixtures\Permissions\ApplicationUserAccess;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

const EVERY_ACCOUNT_CHANGE = ['update', 'delete', 'restore', 'forceDelete', 'replicate'];

beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class]);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $administrator = defaultRole(RolePreset::Administrator);

    // Named after the host's User model, so given here by name: without them every check below refuses.
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny', 'Restore', 'ForceDelete', 'Replicate'] as $ability) {
        $administrator->givePermissionTo(Permission::findOrCreate($ability . ':User', 'web'));
    }

    // Everything an Administrator may do, and one thing more.
    $this->owner = Role::query()->create(['name' => 'site_owner', 'guard_name' => 'web']);
    $this->owner->syncPermissions([...$administrator->permissions()->get(), Permission::findOrCreate('Delete:Site', 'web')]);

    $this->administrator = $administrator;
    $this->editor = defaultRole(RolePreset::Editor);
    $this->author = defaultRole(RolePreset::Author);
    $this->site = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    rolesPerSite(false);
    config(['capell.install.mode' => 'standalone']);
});

dataset('role storage', ['roles shared by every site' => false, 'roles per site' => true]);

function rolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? test()->site->getKey() : null);
    $registrar->forgetCachedPermissions();
}

function defaultRole(RolePreset $preset): Role
{
    return Role::query()->where('name', $preset->roleName())->where('guard_name', 'web')->firstOrFail();
}

function personHolding(Role ...$roles): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();

    foreach ($roles as $role) {
        DB::table('model_has_roles')->insert([
            'role_id' => $role->getKey(),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => test()->site->getKey(),
        ]);
    }

    return $person;
}

/** @return list<string> */
function rolesOnSite(Person $person): array
{
    return array_values($person->getRolesForSite(test()->site)->pluck('name')->sort()->values()->all());
}

/** @param array<int, list<Role>> $rolesByPerson person id => roles */
function siteAccessInput(array $rolesByPerson): SyncSitePermissionsData
{
    return SyncSitePermissionsData::fromArray(['assignments' => array_map(
        static fn (int $userId, array $roles): array => ['user_id' => $userId, 'role_ids' => array_map(static fn (Role $role): int => (int) $role->getKey(), $roles)],
        array_keys($rolesByPerson),
        $rolesByPerson,
    )]);
}

it('lets someone change only accounts that may do no more than they may', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $mixed = personHolding($this->editor, $this->owner);
    $equal = personHolding($this->administrator);
    $weaker = personHolding($this->author);
    rolesPerSite($perSite);
    $gate = Gate::forUser($administrator);

    expect(Gate::getPolicyFor($stronger))->toBeInstanceOf(UserPolicy::class);

    foreach (EVERY_ACCOUNT_CHANGE as $ability) {
        expect($gate->allows($ability, $stronger))->toBeFalse($ability . ' a stronger account')
            ->and($gate->allows($ability, $mixed))->toBeFalse($ability . ' an account with one stronger role')
            ->and($gate->allows($ability, $equal))->toBeTrue($ability . ' an equal account')
            ->and($gate->allows($ability, $weaker))->toBeTrue($ability . ' a weaker account');
    }

    // The account stays visible to the people it works with.
    expect($gate->allows('view', $stronger))->toBeTrue()
        ->and(UserAccountActionGuard::canManage($administrator, $stronger))->toBeFalse()
        ->and(UserAccountActionGuard::canManage($administrator, $equal))->toBeTrue();
})->with('role storage');

it('counts a permission given to the person directly', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $person = personHolding($this->editor);
    DB::table('model_has_permissions')->insert([
        'permission_id' => Permission::findByName('Delete:Site')->getKey(),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => $this->site->getKey(),
    ]);
    rolesPerSite($perSite);

    expect(Gate::forUser($administrator)->allows('update', $person))->toBeFalse();
})->with('role storage');

it('never limits a super admin, and lets everyone change their own account', function (bool $perSite): void {
    $superAdmin = personHolding();
    $superAdmin->assignGlobalRole('super_admin');

    $stronger = personHolding($this->owner);
    $author = personHolding($this->author);
    rolesPerSite($perSite);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    foreach (EVERY_ACCOUNT_CHANGE as $ability) {
        expect(Gate::forUser($superAdmin)->allows($ability, $stronger))->toBeTrue($ability);
    }

    expect(Gate::forUser($author)->allows('update', $author))->toBeTrue()
        ->and(Gate::forUser($stronger)->allows('update', $stronger))->toBeTrue();
})->with('role storage');

it('saves account details when the policy allows it', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $equal = personHolding($this->administrator);
    $before = Person::query()->findOrFail($stronger->getKey())->only(['email', 'password']);
    rolesPerSite($perSite);
    test()->actingAs($administrator);

    Livewire::test(EditUser::class, ['record' => $stronger->getKey()])->assertForbidden();

    expect(Person::query()->findOrFail($stronger->getKey())->only(['email', 'password']))->toBe($before);

    Livewire::test(EditUser::class, ['record' => $equal->getKey()])
        ->fillForm(['email' => 'changed@example.test', 'password' => 'a-long-new-password', 'password_confirmation' => 'a-long-new-password'])
        ->call('save')
        ->assertHasNoFormErrors();
    $equal->refresh();

    expect($equal->getAttribute('email'))->toBe('changed@example.test')
        ->and(Hash::check('a-long-new-password', (string) $equal->getAttribute('password')))->toBeTrue();

    // Someone gives the person a stronger role while the page is open.
    $page = Livewire::test(EditUser::class, ['record' => $equal->getKey()])->fillForm(['email' => 'again@example.test']);
    DB::table('model_has_roles')->where('model_id', $equal->getKey())->update(['role_id' => $this->owner->getKey()]);
    $page->call('save')->assertForbidden();

    expect($equal->refresh()->getAttribute('email'))->toBe('changed@example.test');
})->with('role storage');

it('says which role stops the edit, and keeps that account out of a bulk delete', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $weaker = personHolding($this->author);
    rolesPerSite($perSite);
    test()->actingAs($administrator);

    Livewire::test(ListUsers::class)
        ->assertTableActionDisabled('edit', $stronger)
        ->assertTableActionEnabled('edit', $weaker)
        ->assertSee('You cannot change this account, because it has a role that allows more than yours: Site owner.')
        ->callTableBulkAction('delete', [$stronger->getKey(), $weaker->getKey()]);

    expect(Person::query()->whereKey($stronger->getKey())->exists())->toBeTrue()
        ->and(Person::query()->whereKey($weaker->getKey())->exists())->toBeFalse();
})->with('role storage');

it("works with an application's own UserAccess written for an earlier release", function (bool $perSite): void {
    app()->bind(UserAccess::class, ApplicationUserAccess::class);
    // The snake-case names are the ones the test application's own Role policy checks.
    foreach (['ViewAny:Role', 'View:Role', 'Update:Role', 'view_any_role', 'view_role', 'update_role'] as $name) {
        $this->administrator->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }

    $siteRole = Role::query()->create(['name' => 'site_helper', 'guard_name' => 'web', 'team_id' => $this->site->getKey()]);
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $weaker = personHolding($this->author);
    rolesPerSite($perSite);
    test()->actingAs($administrator);

    expect(Gate::forUser($administrator)->allows('update', $weaker))->toBeTrue()
        ->and(Gate::forUser($administrator)->allows('update', $stronger))->toBeFalse()
        ->and(OutrankingRoles::namesFor($administrator, $stronger))->toBe([]);

    Livewire::test(ListUsers::class)
        ->assertTableActionEnabled('edit', $weaker)
        ->assertTableActionDisabled('edit', $stronger)
        ->assertSee('You cannot change this account.')
        ->assertDontSee('allows more than yours');
    Livewire::test(EditUser::class, ['record' => $weaker->getKey()])->assertOk();
    Livewire::test(EditUser::class, ['record' => $stronger->getKey()])->assertForbidden();
    Livewire::test(ListRoles::class)->assertCanSeeTableRecords([$siteRole]);
    Livewire::test(EditRole::class, ['record' => $siteRole->getKey()])->assertOk();
})->with('role storage');

it('opens the Users list when an account cannot be changed and no role explains it', function (Closure $people): void {
    [$viewer, $person] = $people();
    rolesPerSite(true);
    test()->actingAs($viewer);

    expect(OutrankingRoles::namesFor($viewer, $person))->toBe([]);

    Livewire::test(ListUsers::class)
        ->assertCanSeeTableRecords([$person])
        ->assertTableActionDisabled('edit', $person)
        ->assertSee('You cannot change this account.')
        ->assertDontSee('allows more than yours');
})->with([
    'the person holds a permission directly' => [function (): array {
        $person = personHolding(test()->author);
        DB::table('model_has_permissions')->insert([
            'permission_id' => Permission::findByName('Delete:Site', 'web')->getKey(),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => test()->site->getKey(),
        ]);

        return [personHolding(test()->administrator), $person];
    }],
]);

it('offers no Edit on other people to someone who may only look at them', function (bool $perSite): void {
    $viewerRole = Role::query()->create(['name' => 'people_viewer', 'guard_name' => 'web']);
    $viewerRole->givePermissionTo(['ViewAny:User', 'View:User']);

    $viewer = personHolding($viewerRole);
    $equal = personHolding($viewerRole);
    $stronger = personHolding($this->owner);
    rolesPerSite($perSite);
    test()->actingAs($viewer);

    Livewire::test(ListUsers::class)
        ->assertCanSeeTableRecords([$equal, $stronger])
        ->assertTableActionHidden('edit', $equal)
        ->assertTableActionHidden('edit', $stronger)
        ->assertTableActionVisible('edit', $viewer)
        ->assertDontSee('You cannot change this account');
})->with('role storage');

it('compares permissions in an embedded install, where the roles belong to Capell', function (): void {
    config(['capell.install.mode' => 'embedded', 'auth.providers.users.model' => User::class]);
    $access = resolve(UserAccess::class);
    [$administrator, $withDeveloperTools, $equal, $weaker] = User::factory()->count(4)->create()->all();
    $withDeveloperTools->forceFill([DeveloperTools::COLUMN => true])->save();

    foreach ([$administrator, $withDeveloperTools, $equal] as $person) {
        $access->assignOnSite($person, $this->site, RoleTemplate::Administrator->value);
    }

    $access->assignOnSite($weaker, $this->site, RoleTemplate::Author->value);

    PermissionTeamContext::run($this->site->getKey(), function () use ($administrator, $withDeveloperTools, $equal, $weaker): void {
        $gate = Gate::forUser($administrator);

        expect($gate->allows('update', $withDeveloperTools))->toBeFalse()
            ->and($gate->allows('update', $equal))->toBeTrue()
            ->and($gate->allows('update', $weaker))->toBeTrue()
            ->and(Gate::forUser($withDeveloperTools)->allows('update', $equal))->toBeTrue();
    });
});

it('gives and removes only roles that allow no more than the person may do', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $weaker = personHolding($this->editor);
    rolesPerSite($perSite);
    $sync = resolve(SyncSitePermissionsAction::class);
    $current = [
        (int) $administrator->getKey() => [$this->administrator],
        (int) $stronger->getKey() => [$this->owner],
        (int) $weaker->getKey() => [$this->editor],
    ];
    $refused = [
        'a role above their own' => [(int) $administrator->getKey() => [$this->administrator, $this->owner]],
        'a stronger role for someone else' => [(int) $weaker->getKey() => [$this->owner]],
        'a stronger role taken away' => [(int) $stronger->getKey() => [$this->author]],
    ];

    foreach ($refused as $case => $change) {
        // The Author role added in the same save is allowed on its own; nothing of a refused save is kept.
        $input = siteAccessInput(array_replace($current, [(int) $weaker->getKey() => [$this->editor, $this->author]], $change));

        expect(fn () => $sync->handle($administrator, $this->site, $input))->toThrow(ValidationException::class, 'Site owner', $case);
        expect(fn () => $sync->review($administrator, $this->site, $input))->toThrow(ValidationException::class, 'Site owner', $case);
    }

    expect(rolesOnSite($administrator))->toBe(['administrator'])
        ->and(rolesOnSite($stronger))->toBe(['site_owner'])
        ->and(rolesOnSite($weaker))->toBe(['editor'])
        ->and(fn () => GrantUserSiteAccessAction::run($administrator, $administrator, [['site_id' => (int) $this->site->getKey(), 'role_ids' => [(int) $this->owner->getKey()]]]))
        ->toThrow(AuthorizationException::class);

    // The stronger row stays as it is; equal and weaker roles are given and taken away.
    $input = siteAccessInput(array_replace($current, [(int) $weaker->getKey() => [$this->administrator, $this->author]]));
    $review = $sync->review($administrator, $this->site, $input);
    $sync->handle($administrator, $this->site, $input, $review->confirmationToken());

    expect(rolesOnSite($weaker))->toBe(['administrator', 'author'])
        ->and(rolesOnSite($stronger))->toBe(['site_owner']);
})->with('role storage');

it('lets a super admin give and remove any role on a site', function (bool $perSite): void {
    $superAdmin = personHolding();
    $superAdmin->assignGlobalRole('super_admin');

    $person = personHolding($this->owner);
    $other = personHolding($this->editor);
    rolesPerSite($perSite);
    $sync = resolve(SyncSitePermissionsAction::class);
    $input = siteAccessInput([(int) $person->getKey() => [$this->author], (int) $other->getKey() => [$this->owner]]);
    $sync->handle($superAdmin, $this->site, $input, $sync->review($superAdmin, $this->site, $input)->confirmationToken());

    expect(rolesOnSite($person))->toBe(['author'])
        ->and(rolesOnSite($other))->toBe(['site_owner']);
})->with('role storage');

it('offers only roles the person may give, and shows a stronger role without letting it change', function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $stronger = personHolding($this->owner);
    $weaker = personHolding($this->editor);
    rolesPerSite($perSite);
    test()->actingAs($administrator);

    expect(array_keys(SiteAccessFields::roleOptions($this->site->getKey())))
        ->toContain((int) $this->administrator->getKey(), (int) $this->editor->getKey(), (int) $this->author->getKey())
        ->not->toContain((int) $this->owner->getKey());
    expect(SiteAccessFields::roleOptions(Site::factory()->createOne()->getKey()))->toBe([]);

    $row = static fn (Person $person, Role ...$roles): array => ['user_id' => $person->getKey(), 'role_ids' => array_map(static fn (Role $role): mixed => $role->getKey(), $roles)];

    Livewire::test(EditSite::class, ['record' => $this->site->getRouteKey()])
        ->mountAction('manage_site_permissions')
        ->assertMountedActionModalSee('Also has: Site owner. You cannot change this, because it allows more than you can do on this site.')
        ->fillForm(['assignments' => [$row($administrator, $this->administrator), $row($stronger), $row($weaker, $this->author)]])
        ->goToNextWizardStep()
        ->fillForm(['confirm_revocations' => true])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(rolesOnSite($stronger))->toBe(['site_owner'])
        ->and(rolesOnSite($weaker))->toBe(['author']);

    // A request that sends the stronger role, or leaves its holder out, is refused with the role's name.
    foreach ([
        [$row($administrator, $this->administrator, $this->owner), $row($stronger), $row($weaker, $this->author)],
        [$row($administrator, $this->administrator), $row($weaker, $this->author)],
    ] as $assignments) {
        Livewire::test(EditSite::class, ['record' => $this->site->getRouteKey()])
            ->mountAction('manage_site_permissions')
            ->fillForm(['assignments' => $assignments])
            ->goToNextWizardStep()
            ->assertHasFormErrors();
    }

    expect(rolesOnSite($administrator))->toBe(['administrator'])
        ->and(rolesOnSite($stronger))->toBe(['site_owner']);
})->with('role storage');

it("gives access from a person's page only with roles that allow no more than the giver may do", function (bool $perSite): void {
    $administrator = personHolding($this->administrator);
    $person = personHolding($this->author);
    rolesPerSite($perSite);
    test()->actingAs($administrator);
    $page = static fn () => Livewire::test(EditUser::class, ['record' => $person->getKey()]);
    $grant = static fn (Role $role): array => ['site_access' => [['site_id' => test()->site->getKey(), 'role_ids' => [$role->getKey()]]]];

    $page()->callAction('giveSiteAccess', $grant($this->owner))->assertHasFormErrors();

    expect(rolesOnSite($person))->toBe(['author']);

    $page()->callAction('giveSiteAccess', $grant($this->administrator))->assertHasNoFormErrors();
    $page()->callAction('giveRoleTemplate', ['role' => RolePreset::Editor->value, 'site_id' => $this->site->getKey()])->assertHasNoFormErrors();

    expect(rolesOnSite($person))->toBe(['administrator', 'author', 'editor']);

    // The Editor role is changed to allow something this Administrator may not do.
    $this->editor->givePermissionTo('Delete:Site');
    $other = personHolding($this->author);

    expect(fn () => ApplyRoleTemplateAction::run($administrator, $other, RolePreset::Editor, $this->site))->toThrow(AuthorizationException::class)
        ->and(fn () => ApplyRoleTemplateAction::run($administrator, $administrator, RolePreset::Editor, $this->site))->toThrow(AuthorizationException::class)
        ->and(rolesOnSite($other))->toBe(['author'])
        ->and(rolesOnSite($administrator))->toBe(['administrator']);
})->with('role storage');

/** A Livewire update has just begun: nothing asked yet, nothing written yet. */
function beginAdminRequest(): void
{
    $request = Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST);
    $request->headers->set('X-Livewire', 'true');
    $request->setRouteResolver(static fn (): Route => new Route('POST', '/livewire/update', []));

    app()->instance('request', $request);
}

/** @return array{bool, bool, bool, bool} */
function mayChange(Person $actor, Person $person): array
{
    return [
        Gate::forUser($actor)->allows('update', $person),
        Gate::forUser($actor)->allows('delete', $person),
        resolve(ImpersonationCeiling::class)->permits($actor, $person),
        OutrankingRoles::namesFor($actor, $person) === [],
    ];
}

it('sees a role or permission change made earlier in the same request', function (bool $perSite, Closure $change, Closure $undo): void {
    $actor = personHolding($this->owner);
    $person = personHolding($this->owner);
    rolesPerSite($perSite);
    beginAdminRequest();

    expect(mayChange($actor, $person))->toBe([true, true, true, true]);

    $change($actor, $person);
    expect(mayChange($actor, $person))->toBe([false, false, false, false]);

    $undo($actor, $person);
    expect(mayChange($actor, $person))->toBe([true, true, true, true]);
})->with('role storage')->with([
    'the actor is given a weaker role by a raw query' => [
        fn (Person $actor): int => DB::table('model_has_roles')->where('model_id', $actor->getKey())->update(['role_id' => test()->administrator->getKey()]),
        fn (Person $actor): int => DB::table('model_has_roles')->where('model_id', $actor->getKey())->update(['role_id' => test()->owner->getKey()]),
    ],
    'the person is given a stronger role' => [
        function (Person $actor, Person $person): void {
            $role = Role::query()->create(['name' => 'group_owner', 'guard_name' => 'web']);
            $role->syncPermissions([Permission::findOrCreate('Create:Site', 'web')]);
            DB::table('model_has_roles')->insert(['role_id' => $role->getKey(), 'model_type' => $person->getMorphClass(), 'model_id' => $person->getKey(), 'team_id' => test()->site->getKey()]);
        },
        fn (): ?bool => Role::findByName('group_owner', 'web')->delete(),
    ],
    'a transaction that gave the actor more is rolled back' => [
        function (Person $actor, Person $person): void {
            DB::table('model_has_roles')->where('model_id', $actor->getKey())->update(['role_id' => test()->administrator->getKey()]);
            DB::beginTransaction();
            DB::table('model_has_roles')->where('model_id', $actor->getKey())->update(['role_id' => test()->owner->getKey()]);
            expect(mayChange($actor, $person))->toBe([true, true, true, true]);
            DB::rollBack();
        },
        fn (Person $actor): int => DB::table('model_has_roles')->where('model_id', $actor->getKey())->update(['role_id' => test()->owner->getKey()]),
    ],
]);

it('sees at once that someone was taken off the site they shared', function (bool $perSite): void {
    $actor = personHolding($this->owner);
    $person = personHolding($this->author);
    rolesPerSite($perSite);
    beginAdminRequest();
    $maySee = static fn (): bool => Gate::forUser($actor)->allows('view', $person);

    expect($maySee())->toBeTrue()->and($maySee())->toBeTrue();

    DB::table('model_has_roles')->where('model_id', $person->getKey())->delete();
    expect($maySee())->toBeFalse();
})->with('role storage');

it('keeps an answer for one request only, and none for a queue worker', function (): void {
    $actor = personHolding($this->administrator);
    $person = personHolding($this->administrator);
    $asked = 0;
    $ask = static function () use ($actor, $person, &$asked): int {
        AccountQuestionMemo::remember('test', [$actor, $person], [], static function () use (&$asked): bool {
            $asked++;

            return true;
        });

        return $asked;
    };

    beginAdminRequest();
    expect($ask())->toBe(1)->and($ask())->toBe(1);

    // The next request on the same worker process.
    beginAdminRequest();
    expect($ask())->toBe(2)->and($ask())->toBe(2);

    // A queue worker or console command has a request, but no route.
    resolve('request')->setRouteResolver(static fn (): null => null);
    expect($ask())->toBe(3)->and($ask())->toBe(4);

    // A connection that announces no queries could hide a write.
    beginAdminRequest();
    DB::connection()->unsetEventDispatcher();
    expect($ask())->toBe(5)->and($ask())->toBe(6);
    DB::connection()->setEventDispatcher(resolve(Dispatcher::class));
});

it('answers for the person signed in now, on the site open now, as roles stand now', function (): void {
    rolesPerSite(true);
    $helperRole = Role::query()->create(['name' => 'people_helper', 'guard_name' => 'web']);
    $helperRole->givePermissionTo('Update:User');

    $administrator = personHolding($this->administrator);
    $helper = personHolding($helperRole);
    $editor = personHolding($this->editor);
    $otherSite = Site::factory()->createOne();
    $mayUpdate = static fn (Person $signedIn): bool => tap(auth())->setUser($signedIn)->user()?->can('update', $editor) === true;
    $openSite = static fn (Site $site) => resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());

    // One container throughout, as on a worker that stays up between requests.
    beginAdminRequest();
    expect($mayUpdate($administrator))->toBeTrue()
        ->and($mayUpdate($helper))->toBeFalse('signed in as someone else, as when impersonating')
        ->and($mayUpdate($administrator))->toBeTrue('back to the first person');

    $openSite($otherSite);
    expect($mayUpdate($administrator))->toBeFalse('on a site where neither works');
    $openSite($this->site);
    expect($mayUpdate($administrator))->toBeTrue('back on the first site');

    // The two swap roles part-way through the request.
    DB::table('model_has_roles')->where('model_id', $administrator->getKey())->update(['role_id' => $helperRole->getKey()]);
    DB::table('model_has_roles')->where('model_id', $helper->getKey())->update(['role_id' => $this->administrator->getKey()]);
    $administrator->unsetRelations();
    $helper->unsetRelations();
    expect($mayUpdate($administrator))->toBeFalse('after the swap')
        ->and($mayUpdate($helper))->toBeTrue('after the swap');

    beginAdminRequest();
    expect($mayUpdate($administrator))->toBeFalse('in the next request')
        ->and($mayUpdate($helper))->toBeTrue('in the next request');
});

it('asks again for each job, even when a page request runs the queue', function (): void {
    $actor = personHolding($this->administrator);
    $asked = 0;
    $ask = static function () use ($actor, &$asked): int {
        AccountQuestionMemo::remember('test', [$actor], [], static function () use (&$asked): bool {
            $asked++;

            return true;
        });

        return $asked;
    };

    beginAdminRequest();
    expect($ask())->toBe(1)->and($ask())->toBe(1);

    event(new JobProcessing('sync', new FakeJob));
    expect($ask())->toBe(2)->and($ask())->toBe(2);
});

it('lets an Administrator change an Editor again once a new package permission reaches both roles', function (): void {
    $administrator = personHolding($this->administrator);
    $custom = Role::query()->create(['name' => 'office_manager', 'guard_name' => 'web']);
    $custom->syncPermissions($this->administrator->permissions()->get());

    $manager = personHolding($custom);
    $editor = personHolding($this->editor);
    $this->editor->givePermissionTo(Permission::findOrCreate('fixture.write-articles', 'web'));

    expect(Gate::forUser($administrator)->allows('update', $editor))->toBeFalse();

    GrantAdministratorPackageDefaultsAction::run(['vendor/author-writing' => (new AuthorWritingPermissions)->permissions()]);

    // The upgrade reaches Administrator; a role the site made itself waits for a super admin.
    expect(Gate::forUser($administrator)->allows('update', $editor))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('update', $editor))->toBeFalse();

    $custom->givePermissionTo('fixture.write-articles');

    expect(Gate::forUser($manager)->allows('update', $editor))->toBeTrue();
});

it('lets an Administrator update an Editor before a reset, after it and after an upgrade', function (bool $perSite, PermissionSyncMode $installedAs, array $manifest, Closure $packageInstaller, string $permission): void {
    $package = CapellManifestData::fromArray(capellManifestV3Array(name: 'vendor/fixture', overrides: $manifest));
    CapellCore::registerManifestPackage($package);
    CapellCore::forcePackageInstalled($package->name);
    $packageInstaller();

    if ($installedAs === PermissionSyncMode::Extension) {
        SyncAddedExtensionPermissionsAction::run(new AddedExtensionsData([$package->name => 0]));
    } else {
        SyncCapellPermissionsAction::run($installedAs);
    }

    $this->administrator->givePermissionTo(Permission::findOrCreate('Update:User', 'web'));

    $administrator = personHolding($this->administrator);

    $editor = personHolding($this->editor);
    rolesPerSite($perSite);
    $mayUpdate = static fn (): bool => Gate::forUser($administrator)->allows('update', $editor);

    expect($this->editor->permissions()->where('name', $permission)->exists())->toBeTrue()
        ->and($mayUpdate())->toBeTrue('before a reset');

    ResetRoleToDefaultPermissionsAction::run($this->administrator);
    expect($mayUpdate())->toBeTrue('after a reset of Administrator');

    ResetRoleToDefaultPermissionsAction::run($this->editor);
    expect($this->editor->permissions()->where('name', $permission)->exists())->toBeTrue()
        ->and($mayUpdate())->toBeTrue('after a reset of both');

    foreach ([PermissionSyncMode::Upgrade, PermissionSyncMode::Install] as $mode) {
        SyncCapellPermissionsAction::run($mode);
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();

        expect($mayUpdate())->toBeTrue('after ' . $mode->name)
            ->and($this->editor->permissions()->where('name', $permission)->exists())->toBeTrue();
    }
})->with('role storage')->with([PermissionSyncMode::Upgrade, PermissionSyncMode::Extension])->with([
    // The package's own installer may give it before Capell records anything.
    'a package that names Author and Editor' => [
        ['contributes' => [['type' => 'permission', 'class' => AuthorWritingPermissions::class]]],
        function (): void {
            Permission::findOrCreate('fixture.write-articles', 'web');
            defaultRole(RolePreset::Author)->givePermissionTo('fixture.write-articles');
            defaultRole(RolePreset::Editor)->givePermissionTo('fixture.write-articles');
        },
        'fixture.write-articles',
    ],
    // HTML Cache: a plain list in the manifest, and a migration that gives two of the three.
    'a package with a plain list and its own migration' => [
        ['permissions' => ['capell-html-cache.view', 'capell-html-cache.clear', 'capell-html-cache.maintenance.manage']],
        function (): void {
            foreach (['capell-html-cache.view', 'capell-html-cache.clear', 'capell-html-cache.maintenance.manage'] as $name) {
                Permission::findOrCreate($name, 'web');
            }

            foreach ([RolePreset::Editor, RolePreset::Administrator] as $preset) {
                defaultRole($preset)->givePermissionTo(['capell-html-cache.view', 'capell-html-cache.clear']);
            }
        },
        'capell-html-cache.clear',
    ],
]);

it('opens your own account only when your role opens the Users screen', function (string $role, bool $opens): void {
    $person = personHolding($this->{$role});
    test()->actingAs($person);

    $page = Livewire::test(EditUser::class, ['record' => $person->getKey()]);

    $opens ? $page->assertSuccessful() : $page->assertForbidden();
})->with(['Author' => ['author', false], 'Editor' => ['editor', false], 'Administrator' => ['administrator', true]]);
