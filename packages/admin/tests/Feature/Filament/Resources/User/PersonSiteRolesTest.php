<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\ChangeUserSiteAccessAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Users\Actions\SiteRoleActions;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Users\PersonSiteRoles;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

dataset('role storage', ['roles shared by every site' => [false], 'roles per site' => [true]]);

beforeEach(function (): void {
    config(['filament-shield.panel_user.enabled' => true, 'auth.providers.users.model' => Person::class]);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    // Named after the host's User model, so given here by name: without them an Administrator opens nobody's page.
    foreach (['ViewAny:User', 'View:User', 'Update:User'] as $permission) {
        Role::findByName('administrator')->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $this->sites = collect(['Alpha', 'Beta', 'Gamma'])->map(fn (string $name): Site => Site::factory()->createOne(['name' => $name]))->all();
});

afterEach(function (): void {
    auth()->logout();
    keepRolesPerSite(false);
});

function keepRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

function roleIdOf(string $role): int
{
    return (int) Role::query()->where('name', $role)->whereNull('team_id')->firstOrFail()->getKey();
}

/** @param array<int|string, string> $roles index of the site, or "account" => role */
function personWith(array $roles, string $name = 'Sam Jones'): Person
{
    $person = Person::query()->whereKey(test()->createUser(['name' => $name])->getKey())->firstOrFail();
    GrantPanelAccessAction::run($person);

    foreach ($roles as $where => $role) {
        DB::table('model_has_roles')->insert([
            'role_id' => roleIdOf($role),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => is_int($where) ? test()->sites[$where]->getKey() : null,
        ]);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return $person;
}

/** @return array<string, list<string>> site name, or "account" => the roles stored there */
function storedRoles(Person $person): array
{
    $stored = [];
    $rows = DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->leftJoin((new Site)->getTable() . ' as held_on', 'held_on.id', '=', 'model_has_roles.team_id')
        ->where('model_id', $person->getKey())
        ->orderBy('held_on.name')->orderBy('roles.name')
        ->get(['held_on.name as site', 'roles.name as role']);

    foreach ($rows as $row) {
        $stored[$row->site === null ? 'account' : (string) $row->site][] = (string) $row->role;
    }

    return $stored;
}

/** Everyone who opens this site's page in the admin gets it through the real routes and middleware. */
function opensPageOf(Person $person, Site $site): bool
{
    static $pages = [];
    $page = $pages[$site->uuid ?? $site->getKey()] = Page::factory()->for($site)->createOne();
    $previous = auth()->user();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->actingAs(Person::query()->whereKey($person->getKey())->firstOrFail());
    $status = test()->get(PageResource::getUrl('edit', ['record' => $page, 'site' => $site->getKey()]))->status();

    if ($previous !== null) {
        test()->actingAs($previous);
    }

    expect($status)->toBeIn([200, 403, 404]);

    return $status === 200;
}

function mayPublishOn(Person $person, Site $site): bool
{
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return Person::query()->whereKey($person->getKey())->firstOrFail()->hasPermissionForSite($site, 'Publish:Page');
}

function personPage(Person $person): Testable
{
    return Livewire::test(EditUser::class, ['record' => $person->getKey()]);
}

function onEverySite(string $action): TestAction
{
    return TestAction::make($action)->schemaComponent('siteRoles');
}

function onOneSite(string $action, Site $site): TestAction
{
    return TestAction::make($action)->schemaComponent('siteRoles.siteRolesList')->arguments(['site' => $site->getKey()]);
}

it('says in plain words what someone can do on each site', function (array $roles, string $says, bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));

    test()->get(UserResource::getUrl('edit', ['record' => personWith($roles)]))
        ->assertOk()
        ->assertSeeText('What they can do')
        ->assertSeeText($says);
})->with([
    'the same on every site' => [['editor', 'editor', 'editor'], 'Editor on all 3 sites.'],
    'the same on some sites' => [['author', 'author'], 'Author on 2 of 3 sites.'],
    'one site' => [[1 => 'administrator'], 'Administrator on Beta.'],
    'a different role on one site' => [['editor', 'editor', 'author'], 'Editor on 2 of 3 sites. Author on Gamma.'],
    'super admin' => [['account' => 'super_admin'], 'Super admin. Can open every site and change everything on it.'],
    'no site' => [[], 'Cannot open any site.'],
    'an account-wide role only' => [['account' => 'editor'], 'Cannot open any site.'],
])->with('role storage');

it('changes a role on all their sites in one step and keeps every site', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor', 'editor']);
    $colleague = personWith(['editor', 'editor', 'editor'], 'Colleague');
    expect(mayPublishOn($person, $this->sites[0]))->toBeTrue();

    personPage($person)
        ->mountAction(onEverySite(SiteRoleActions::CHANGE_ON_ALL))
        ->assertMountedActionModalSee('Change what Sam Jones can do on all their sites')
        ->assertMountedActionModalSee('Now: Editor on all 3 sites. The role you choose replaces what they have on Alpha, Beta and Gamma.')
        ->setActionData(['role_id' => roleIdOf('author')])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Site access changed')
        ->assertSee('Author on all 3 sites.');

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['author'], 'Beta' => ['author'], 'Gamma' => ['author']])
        ->and(storedRoles($colleague))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['editor'], 'Gamma' => ['editor']]);

    foreach ($this->sites as $site) {
        expect(opensPageOf($person, $site))->toBeTrue()
            ->and(mayPublishOn($person, $site))->toBeFalse();
    }
})->with('role storage');

it('changes one site and leaves the others', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);

    personPage($person)
        ->callAction(onOneSite(SiteRoleActions::CHANGE_ON_ONE, $this->sites[1]), ['role_id' => roleIdOf('author')])
        ->assertHasNoActionErrors()
        ->assertSee('Editor on Alpha. Author on Beta.');

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['author']])
        ->and(mayPublishOn($person, $this->sites[0]))->toBeTrue()
        ->and(mayPublishOn($person, $this->sites[1]))->toBe(! $perSite);
})->with('role storage');

it('says that roles add up across sites only where they do and it matters', function (bool $perSite, array $roles, bool $said): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $page = personPage(personWith($roles));
    $notice = 'On each one they can do everything these roles allow: ';

    $said ? $page->assertSee($notice . 'Author and Editor.') : $page->assertDontSee($notice);
})->with([
    'shared, different roles' => [false, ['author', 'editor'], true],
    'shared, with an account-wide role' => [false, ['author', 'account' => 'editor'], true],
    'shared, one role' => [false, ['editor', 'editor'], false],
    'per site, different roles' => [true, ['author', 'editor'], false],
]);

it('really takes someone off one site', function (bool $perSite, array $alsoHolds): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor', ...$alsoHolds]);
    expect(opensPageOf($person, $this->sites[1]))->toBeTrue();

    personPage($person)
        ->mountAction(onOneSite(SiteRoleActions::REMOVE_FROM_ONE, $this->sites[1]))
        ->assertMountedActionModalSee('Remove Sam Jones from Beta?')
        ->callMountedAction()
        ->assertNotified('Site access changed')
        ->assertSee('Editor on Alpha.');

    expect(storedRoles($person))->not->toHaveKey('Beta')
        ->and(opensPageOf($person, $this->sites[0]))->toBeTrue()
        ->and(opensPageOf($person, $this->sites[1]))->toBeFalse();
})->with('role storage')->with(['site roles only' => [[]], 'an account-wide Editor role too' => [['account' => 'editor']]]);

it('really takes someone off all their sites', function (bool $perSite, array $alsoHolds): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'author', ...$alsoHolds]);

    personPage($person)
        ->callAction(onEverySite(SiteRoleActions::REMOVE_FROM_ALL))
        ->assertNotified('Site access changed')
        ->assertSee('Cannot open any site.');

    expect(array_keys(storedRoles($person)))->toBe(['account'])
        ->and(SiteAccess::forActor($person->fresh(), acrossAssignedSites: true)->allowedSiteIds())->toBe([]);

    foreach ($this->sites as $site) {
        expect(opensPageOf($person, $site))->toBeFalse();
    }
})->with('role storage')->with(['site roles only' => [[]], 'an account-wide Editor role too' => [['account' => 'editor']]]);

/** Sends what the button sends, without the button having to be on the page. */
function forgeRequest(Testable $page, string $action, Site $site): void
{
    $all = in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL], true);

    $page->call('mountAction', $action, $all ? [] : ['site' => $site->getKey()], ['schemaComponent' => $all ? 'form.siteRoles' : 'form.siteRoles.siteRolesList'])
        ->set('mountedActions.0.data.role_id', roleIdOf('editor'))
        ->call('callMountedAction');
}

dataset('site role buttons', [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::CHANGE_ON_ONE, SiteRoleActions::REMOVE_FROM_ALL, SiteRoleActions::REMOVE_FROM_ONE]);

it('changes nothing for an Administrator who sends the request a super admin would', function (bool $perSite, string $action): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    $administrator = personWith(['administrator', 'administrator', 'administrator'], 'Site manager');
    $person = personWith(['author', 'author', 'author']);
    $before = storedRoles($person);

    test()->actingAs($administrator);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($perSite ? $this->sites[0]->getKey() : null);
    $page = personPage($person)->assertOk()->assertSee('What they can do')->assertDontSee('Change role')->assertDontSee('Remove access');

    try {
        forgeRequest($page, $action, $this->sites[0]);
    } catch (Throwable) {
        // However the request is turned away, what matters is that nothing was written.
    }

    expect(storedRoles($person))->toBe($before);

    // The same request from a super admin goes through, so it is the person who was refused and not the request.
    test()->actingAs($owner);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    forgeRequest(personPage($person), $action, $this->sites[0]);
    expect(storedRoles($person))->not->toBe($before);
})->with('role storage')->with('site role buttons');

it('gives an Editor or Author no way to the page, and refuses the change itself', function (bool $perSite, string $role, ?string $newRole): void {
    keepRolesPerSite($perSite);
    $actor = personWith([$role, $role, $role], 'Colleague');
    $person = personWith(['author', 'author', 'author']);
    $before = storedRoles($person);
    test()->actingAs($actor);

    expect(test()->get(UserResource::getUrl('edit', ['record' => $person, 'site' => $this->sites[0]->getKey()]))->status())->toBeIn([403, 404])
        ->and(function () use ($actor, $person, $newRole): void {
            ChangeUserSiteAccessAction::run($actor, $person, [(int) $this->sites[0]->getKey()], $newRole === null ? null : roleIdOf($newRole));
        })->toThrow(AuthorizationException::class)
        ->and(storedRoles($person))->toBe($before);
})->with('role storage')->with(['editor' => ['editor'], 'author' => ['author']])->with(['change' => ['editor'], 'remove' => [null]]);

it('shows an Administrator only the sites they work on themselves', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    $administrator = personWith(['administrator', 'administrator'], 'Site manager');
    test()->actingAs($administrator);

    test()->get(UserResource::getUrl('edit', ['record' => personWith(['author', 'author']), 'site' => $this->sites[0]->getKey()]))
        ->assertOk()
        ->assertSeeText('Author on 2 of the sites you work on.')
        ->assertDontSeeText('Change role on all sites')
        ->assertDontSeeText('Account-wide roles');
})->with('role storage');

it('never names a site the signed-in person does not work on', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    $administrator = personWith(['administrator', 'administrator'], 'Site manager');
    $person = personWith(['author', 2 => 'editor']);

    $seen = PersonSiteRoles::seenBy($administrator, $person);

    expect(array_column($seen->sites, 'siteName'))->toBe(['Alpha'])
        ->and($seen->summary())->toBe('Author on Alpha.');
})->with('role storage');

it('never lets a super admin change what they can do themselves', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin', 0 => 'editor'], 'Owner');
    personWith(['account' => 'super_admin'], 'Second owner');
    $before = storedRoles($owner);
    test()->actingAs($owner);

    personPage($owner)
        ->assertDontSee('Change role')
        ->assertDontSee('Remove access')
        ->assertSee('You cannot change what you can do yourself. Ask another super admin.')
        ->set('data.roles', [(string) roleIdOf('editor')])
        ->set('data.name', 'Renamed owner')
        ->call('save');

    expect(storedRoles($owner))->toBe($before)
        ->and(ChangeUserSiteAccessAction::allows($owner, $owner))->toBeFalse()
        ->and(function () use ($owner): void {
            ChangeUserSiteAccessAction::run($owner, $owner, [(int) $this->sites[0]->getKey()], null);
        })->toThrow(ValidationException::class)
        ->and(storedRoles($owner))->toBe($before);
})->with('role storage');

it('leaves roles to the host on an embedded install', function (): void {
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    $person = personWith(['editor']);
    $before = storedRoles($person);
    config(['capell.install.mode' => 'embedded']);
    app()->forgetInstance(UserAccess::class);
    test()->actingAs($owner);

    expect(ChangeUserSiteAccessAction::allows($owner, $person))->toBeFalse()
        ->and(function () use ($owner, $person): void {
            ChangeUserSiteAccessAction::run($owner, $person, [(int) $this->sites[0]->getKey()], null);
        })->toThrow(AuthorizationException::class)
        ->and(storedRoles($person))->toBe($before);
});

it('lets another super admin take super admin away, but never from the last one', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    $second = personWith(['account' => 'super_admin'], 'Second owner');
    test()->actingAs($owner);

    personPage($second)->set('data.roles', [])->call('save')->assertHasNoFormErrors();
    personPage($owner)->set('data.roles', [])->call('save');

    expect(storedRoles($second))->toBe(['account' => ['panel_user']])
        ->and(storedRoles($owner))->toBe(['account' => ['panel_user', 'super_admin']]);
})->with('role storage');

it('keeps every site when the account-wide roles are changed', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'author', 'account' => 'editor']);

    personPage($person)
        ->assertSchemaStateSet(['roles' => [(string) roleIdOf('editor')]])
        ->fillForm(['roles' => [(string) roleIdOf('administrator')]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(storedRoles($person))->toBe(['account' => ['administrator', 'panel_user'], 'Alpha' => ['editor'], 'Beta' => ['author']]);

    personPage($person)->fillForm(['roles' => []])->call('save')->assertHasNoFormErrors();

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['author']]);
})->with('role storage');

it('folds the account-wide roles away for someone who has none', function (array $roles, bool $folded): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));

    personPage(personWith($roles))->assertFormFieldExists('roles', function (CheckboxList $field) use ($folded): bool {
        $section = $field->getContainer()->getParentComponent();

        return $section instanceof Section && $section->isCollapsed() === $folded && $section->getHeading() === 'Account-wide roles';
    });
})->with([
    'roles on sites only' => [['editor', 'editor'], true],
    'an account-wide role' => [['account' => 'editor'], false],
]);

it('ignores account-wide roles sent by anyone but a super admin', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    $person = personWith(['author']);
    test()->actingAs(personWith(['administrator'], 'Site manager'));
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($perSite ? $this->sites[0]->getKey() : null);

    personPage($person)
        ->assertFormFieldHidden('roles')
        ->set('data.roles', [(string) roleIdOf('super_admin')])
        ->set('data.name', 'Renamed')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($person->fresh()?->getAttribute('name'))->toBe('Renamed')
        ->and(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['author']]);
})->with('role storage');

it('does not put someone back on a site they were taken off while the box was open', function (): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);
    $page = personPage($person)->mountAction(onOneSite(SiteRoleActions::CHANGE_ON_ONE, $this->sites[1]));
    DB::table('model_has_roles')->where('model_id', $person->getKey())->where('team_id', $this->sites[1]->getKey())->delete();

    $page->setActionData(['role_id' => roleIdOf('author')])->callMountedAction()->assertNotified('Site access was not changed');

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor']]);
});

it('changes no site when one of them is refused', function (): void {
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    $person = personWith(['editor', 'editor']);

    expect(function () use ($owner, $person): void {
        ChangeUserSiteAccessAction::run($owner, $person, array_values(array_map(fn (Site $site): int => (int) $site->getKey(), $this->sites)), roleIdOf('author'));
    })
        ->toThrow(ValidationException::class)
        ->and(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['editor']]);
});

it('offers neither super admin nor the sign-in role as what someone can do on a site', function (string $role): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);

    personPage($person)
        ->callAction(onEverySite(SiteRoleActions::CHANGE_ON_ALL), ['role_id' => roleIdOf($role)])
        ->assertHasActionErrors(['role_id']);

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['editor']]);
})->with(['super_admin', 'panel_user']);

/** @return list<int> where the person still holds a role that is not on one of their live sites, by site id */
function rolesOnGoneSites(Person $person): array
{
    return array_values(DB::table('model_has_roles')->where('model_id', $person->getKey())->whereNotNull('team_id')
        ->whereNotIn('team_id', Site::query()->pluck('id')->all())
        ->pluck('team_id')->map(fn (mixed $id): int => (int) $id)->all());
}

/** What the panel asks of an installed site's User model: does this account hold the sign-in role? */
function maySignIn(Person $person): bool
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return Person::query()->whereKey($person->getKey())->firstOrFail()->hasRole(Utils::getPanelUserRoleName());
}

dataset('held elsewhere', [
    'for the whole account' => ['account'],
    'on a site in the bin' => ['bin'],
    'on a site deleted for good' => ['deleted'],
]);

/** Editor on Alpha and Beta, and Editor once more where the list of sites does not show it. */
function editorAlsoHeld(string $where): Person
{
    $person = personWith(['editor', 'editor', $where === 'account' ? 'account' : 2 => 'editor']);

    match ($where) {
        'bin' => test()->sites[2]->delete(),
        'deleted' => test()->sites[2]->forceDelete(),
        default => null,
    };

    return $person;
}

it('leaves them able to do what the page says and no more, once their role is changed on all sites', function (bool $perSite, string $where): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = editorAlsoHeld($where);

    personPage($person)
        ->callAction(onEverySite(SiteRoleActions::CHANGE_ON_ALL), ['role_id' => roleIdOf('author')])
        ->assertNotified('Site access changed')
        ->assertSee($where === 'account' ? 'Author on 2 of 3 sites.' : 'Author on all 2 sites.')
        ->assertDontSee('count on all their sites');

    expect(rolesOnGoneSites($person))->toBe([])
        ->and(maySignIn($person))->toBeTrue();

    foreach ([$this->sites[0], $this->sites[1]] as $site) {
        expect(opensPageOf($person, $site))->toBeTrue()
            ->and(mayPublishOn($person, $site))->toBeFalse();
    }
})->with('role storage')->with('held elsewhere');

it('closes every site when they are removed from all sites, even one brought back from the bin', function (bool $perSite, string $where): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = editorAlsoHeld($where);

    personPage($person)->callAction(onEverySite(SiteRoleActions::REMOVE_FROM_ALL))->assertNotified('Site access changed');

    if ($where === 'bin') {
        $this->sites[2]->restore();
    }

    expect(rolesOnGoneSites($person))->toBe([])
        ->and($perSite || ! mayPublishOn($person, $this->sites[0]))->toBeTrue()
        ->and(maySignIn($person))->toBeTrue();

    foreach ($where === 'deleted' ? [$this->sites[0], $this->sites[1]] : $this->sites as $site) {
        expect(opensPageOf($person, $site))->toBeFalse();
    }
})->with('role storage')->with('held elsewhere');

it('names in the box what else will be taken away', function (string $action, string $where, string $says): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));

    personPage(editorAlsoHeld($where))->mountAction(onEverySite($action))->assertMountedActionModalSee($says);
    personPage(personWith(['editor', 'editor']))->mountAction(onEverySite($action))->assertMountedActionModalDontSee('This also takes away');
})->with([SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL])->with([
    'for the whole account' => ['account', 'This also takes away the roles they hold for the whole account: Editor.'],
    'on a site in the bin' => ['bin', 'This also takes away what they could do on sites that are in the bin or deleted.'],
    'on a site deleted for good' => ['deleted', 'This also takes away what they could do on sites that are in the bin or deleted.'],
]);

it('offers both steps for someone on one site who holds a role elsewhere', function (): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));

    personPage(personWith(['author', 'account' => 'editor']))->assertSee('Change role on all sites')->assertSee('Remove from all sites');
    personPage(personWith(['author']))->assertDontSee('Change role on all sites')->assertDontSee('Remove from all sites');
});

it('lets a super admin clear a role left on a deleted site when no other site is left', function (): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith([2 => 'editor']);
    $this->sites[2]->forceDelete();

    personPage($person)
        ->assertDontSee('Change role on all sites')
        ->mountAction(onEverySite(SiteRoleActions::REMOVE_FROM_ALL))
        ->assertMountedActionModalDontSee('will no longer be able to open')
        ->callMountedAction()
        ->assertNotified('Site access changed');

    expect(rolesOnGoneSites($person))->toBe([]);
});

it('leaves an account-wide role alone where each site keeps its own roles', function (): void {
    keepRolesPerSite(true);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = editorAlsoHeld('account');

    personPage($person)->mountAction(onEverySite(SiteRoleActions::CHANGE_ON_ALL))
        ->assertMountedActionModalDontSee('This also takes away')
        ->setActionData(['role_id' => roleIdOf('author')])
        ->callMountedAction();

    expect(storedRoles($person))->toBe(['account' => ['editor', 'panel_user'], 'Alpha' => ['author'], 'Beta' => ['author']]);
});

it('refuses as out of date when their access changed while the box was open', function (string $action, bool $newSite): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);
    $page = personPage($person)->mountAction(onEverySite($action));
    DB::table('model_has_roles')->insert(['role_id' => roleIdOf('administrator'), 'model_type' => $person->getMorphClass(), 'model_id' => $person->getKey(), 'team_id' => $newSite ? $this->sites[2]->getKey() : null]);
    $before = storedRoles($person);

    if ($action === SiteRoleActions::CHANGE_ON_ALL) {
        $page->setActionData(['role_id' => roleIdOf('author')]);
    }

    $page->callMountedAction()->assertNotified('Site access was not changed');

    expect(storedRoles($person))->toBe($before);
})->with([SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL])->with(['another site' => [true], 'an account-wide role' => [false]]);

it('warns in the one-site box only where roles held elsewhere still count there', function (bool $perSite, array $roles, bool $warned): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $page = personPage(personWith($roles))->mountAction(onOneSite(SiteRoleActions::CHANGE_ON_ONE, $this->sites[0]));
    $warning = 'Whatever you choose here, they can still do everything these roles allow: Editor.';

    $warned ? $page->assertMountedActionModalSee($warning) : $page->assertMountedActionModalDontSee('Whatever you choose here');
})->with([
    'shared, Editor on another site' => [false, ['author', 'editor'], true],
    'shared, Editor for the whole account' => [false, ['author', 'account' => 'editor'], true],
    'shared, nothing elsewhere' => [false, ['editor'], false],
    'per site, Editor on another site' => [true, ['author', 'editor'], false],
]);

/**
 * Somebody whose sign-in role was given on Alpha and not for the account.
 *
 * @param  array<int|string, string>  $roles
 */
function signsInThroughAlpha(array $roles): Person
{
    $person = personWith($roles);
    DB::table('model_has_roles')->where('model_id', $person->getKey())->whereNull('team_id')->where('role_id', Role::findByName('panel_user')->getKey())
        ->update(['team_id' => test()->sites[0]->getKey()]);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return $person;
}

it('says in the box when a change lets somebody sign in', function (string $action, bool $perSite, array $roles): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    test()->actingAs($owner);
    $person = signsInThroughAlpha($roles);
    $all = in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL], true);
    $changing = in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::CHANGE_ON_ONE], true);
    $notice = 'They cannot sign in now. With a role that works in the admin, they can sign in after this change.';

    // A role kept for one site is not asked for when somebody signs in.
    expect(maySignIn($person))->toBe(! $perSite)
        ->and(opensPageOf($person, $this->sites[0]))->toBe(! $perSite);

    if ($all && count($roles) === 1) {
        // The page has no such button for one site, so the request goes to the action itself.
        resolve(ChangeUserSiteAccessAction::class)->onAllSites($owner, $person, $changing ? roleIdOf('author') : null, PersonSiteRoles::seenBy($owner, $person)->fingerprint());
    } else {
        $page = personPage($person)->mountAction($all ? onEverySite($action) : onOneSite($action, $this->sites[0]));
        $perSite && $changing ? $page->assertMountedActionModalSee($notice) : $page->assertMountedActionModalDontSee($notice);

        if ($changing) {
            $page->setActionData(['role_id' => roleIdOf('author')]);
        }

        $page->callMountedAction()->assertNotified('Site access changed');
    }

    $signsIn = ! $perSite || $changing;

    expect(maySignIn($person))->toBe($signsIn)
        ->and(opensPageOf($person, $this->sites[0]))->toBe($changing)
        ->and(opensPageOf($person, $this->sites[1]))->toBe($signsIn && count($roles) > 1 && $action !== SiteRoleActions::REMOVE_FROM_ALL);
})->with('site role buttons')->with('role storage')->with(['two sites' => [['editor', 'editor']], 'their only site' => [['editor']]]);

it('leaves the sign-in role for the whole account alone, also on the only site somebody works on', function (string $action, bool $perSite, string $role): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    test()->actingAs($owner);
    $person = personWith([$role]);
    $changing = in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::CHANGE_ON_ONE], true);
    $newRole = $changing ? roleIdOf($role === 'author' ? 'editor' : 'author') : null;

    in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL], true)
        ? resolve(ChangeUserSiteAccessAction::class)->onAllSites($owner, $person, $newRole, PersonSiteRoles::seenBy($owner, $person)->fingerprint())
        : ChangeUserSiteAccessAction::run($owner, $person, [$this->sites[0]->getKey()], $newRole);

    expect(maySignIn($person))->toBeTrue()
        ->and(opensPageOf($person, $this->sites[0]))->toBe($changing)
        ->and(opensPageOf($person, $this->sites[1]))->toBeFalse();
})->with('site role buttons')->with('role storage')->with(['author', 'editor', 'administrator']);

it('says in the box for one site who can still sign in', function (array $roles, bool $perSite, bool $onAlphaOnly, ?string $says): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = $onAlphaOnly ? signsInThroughAlpha($roles) : personWith($roles);
    $page = personPage($person)->mountAction(onOneSite(SiteRoleActions::REMOVE_FROM_ONE, $this->sites[0]))
        ->assertMountedActionModalSee('will no longer be able to open Alpha.');

    $says === null ? $page->assertMountedActionModalDontSee('They can still sign in') : $page->assertMountedActionModalSee($says);
})->with([
    'their only site' => [['editor'], false, false, 'They can still sign in, but will see no pages.'],
    'their only site, signed in through it' => [['editor'], false, true, 'They can still sign in, but will see no pages.'],
    'one of two sites' => [['editor', 'editor'], false, false, 'They can still sign in to work on their other sites.'],
    'roles per site' => [['editor', 'editor'], true, false, 'They can still sign in to work on their other sites.'],
    'roles per site, sign-in on Alpha only' => [['editor', 'editor'], true, true, null],
]);

it('speaks of other sites only to somebody who has them', function (string $action, array $roles, bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $box = personPage(personWith($roles))->mountAction(onOneSite($action, $this->sites[0]))->assertMountedActionModalSee('Alpha');

    count($roles) > 1
        ? $box->assertMountedActionModalSee('Their other sites stay as they are.')
        : $box->assertMountedActionModalDontSee('other sites');
})->with([SiteRoleActions::CHANGE_ON_ONE, SiteRoleActions::REMOVE_FROM_ONE])->with(['their only site' => [['editor']], 'one of two' => [['editor', 'editor']]])->with('role storage');

/** A role of the application's own, for the same accounts. */
function applicationRole(?string $permission): Role
{
    $role = Role::query()->create(['name' => 'wholesale_customer', 'guard_name' => 'web']);

    if ($permission !== null) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $role;
}

dataset('changes to all sites', [
    'made an Author' => [SiteRoleActions::CHANGE_ON_ALL, 'author'],
    'taken off' => [SiteRoleActions::REMOVE_FROM_ALL, null],
]);

it('keeps a role of the application when somebody is changed on all sites', function (string $action, ?string $newRole, ?string $permission, int|string $where): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $wholesale = applicationRole($permission);
    $person = personWith(['editor', 'editor', $where => $wholesale->name]);

    $page = personPage($person)
        ->mountAction(onEverySite($action))
        ->assertMountedActionModalSee('They keep these roles, which allow nothing in Capell: Wholesale customer.')
        ->assertMountedActionModalDontSee('This also takes away');

    if ($newRole !== null) {
        $page->setActionData(['role_id' => roleIdOf($newRole)]);
    }

    $page->callMountedAction()
        ->assertNotified('Site access changed');

    expect(storedRoles($person))->toBe($newRole === null
        ? ['account' => ['panel_user', 'wholesale_customer']]
        : ['account' => ['panel_user', 'wholesale_customer'], 'Alpha' => [$newRole], 'Beta' => [$newRole], ...($where === 2 ? ['Gamma' => [$newRole]] : [])])
        ->and(opensPageOf($person, $this->sites[0]))->toBe($newRole !== null)
        ->and(mayPublishOn($person, $this->sites[0]))->toBeFalse();

    if ($newRole === null) {
        expect(opensPageOf($person, $this->sites[2]))->toBeFalse();
    }
})->with('changes to all sites')
    ->with(['with no permission' => [null], 'with a permission of its own' => ['orders.see-prices']])
    ->with(['for the whole account' => ['account'], 'on a site' => [2]]);

it('takes a role away that allows something in Capell, whoever made it', function (string $action, ?string $newRole, string $permission): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor', 'account' => applicationRole($permission)->name]);

    $page = personPage($person)
        ->mountAction(onEverySite($action))
        ->assertMountedActionModalSee('This also takes away the roles they hold for the whole account: Wholesale customer.');

    if ($newRole !== null) {
        $page->setActionData(['role_id' => roleIdOf($newRole)]);
    }

    $page->callMountedAction();

    expect(storedRoles($person)['account'])->toBe(['panel_user']);
})->with('changes to all sites')->with(['Publish:Page', 'View:Media', 'page.*']);

it('takes a role away that a page type is kept for', function (string $action, ?string $newRole, int|string $where, bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $legal = applicationRole(null);
    $type = Blueprint::factory()->page()->createOne();
    $type->syncRoleRestrictions([(int) $legal->getKey()]);

    $page = Page::factory()->site($this->sites[1])->type($type)->createOne();
    $person = personWith(['editor', 'editor', $where => $legal->name]);

    $box = personPage($person)
        ->mountAction(onEverySite($action))
        ->assertMountedActionModalDontSee('which allow nothing in Capell');

    if ($where === 'account') {
        $box->assertMountedActionModalSee('This also takes away the roles they hold for the whole account: Wholesale customer.');
    }

    if ($newRole !== null) {
        $box->setActionData(['role_id' => roleIdOf($newRole)]);
    }

    $box->callMountedAction()->assertNotified('Site access changed');

    expect(storedRoles($person)['account'])->toBe(['panel_user'])
        ->and($page->isAccessibleByUser($person))->toBeFalse();
})->with('changes to all sites')->with(['for the whole account' => ['account'], 'on another site' => [2]])->with('role storage');

it('names a role that a page type is kept for in the box for one site too', function (bool $kept): void {
    keepRolesPerSite(true);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $legal = applicationRole(null);

    if ($kept) {
        Blueprint::factory()->page()->createOne()->syncRoleRestrictions([(int) $legal->getKey()]);
    }

    $box = personPage(personWith(['editor', 'editor', 'account' => $legal->name]))->mountAction(onOneSite(SiteRoleActions::CHANGE_ON_ONE, $this->sites[0]));

    $kept
        ? $box->assertMountedActionModalSee('they keep the roles they hold for the whole account: Wholesale customer.')
        : $box->assertMountedActionModalDontSee('for the whole account');
})->with(['kept for a page type' => true, 'kept for none' => false]);

it('says which roles of the application stay where each site keeps its own roles', function (string $action, ?string $newRole, int|string $where, string $says, string $doesNotSay, array $left): void {
    keepRolesPerSite(true);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor', $where => applicationRole(null)->name]);

    $box = personPage($person)
        ->mountAction(onEverySite($action))
        ->assertMountedActionModalSee($says)
        ->assertMountedActionModalDontSee($doesNotSay);

    if ($newRole !== null) {
        $box->setActionData(['role_id' => roleIdOf($newRole)]);
    }

    $box->callMountedAction()->assertNotified('Site access changed');

    expect(storedRoles($person)['account'])->toBe($left)
        ->and(opensPageOf($person, $this->sites[2]))->toBe($newRole !== null && $where === 2);
})->with('changes to all sites')->with([
    'for the whole account' => ['account', 'They keep these roles, which allow nothing in Capell: Wholesale customer.', 'This also takes away', ['panel_user', 'wholesale_customer']],
    'on a site' => [2, 'This also takes away these roles on those sites: Wholesale customer.', 'They keep these roles', ['panel_user']],
]);

it('lets somebody sign in as the box says, also when their role stays the same', function (string $action, bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);
    DB::table('model_has_roles')->where('model_id', $person->getKey())->where('role_id', roleIdOf('panel_user'))->delete();
    expect(maySignIn($person))->toBeFalse();

    personPage($person)
        ->mountAction($action === SiteRoleActions::CHANGE_ON_ALL ? onEverySite($action) : onOneSite($action, $this->sites[0]))
        ->assertMountedActionModalSee('With a role that works in the admin, they can sign in after this change.')
        ->callMountedAction()
        ->assertNotified('Site access changed');

    expect(maySignIn($person))->toBeTrue()
        ->and(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor'], 'Beta' => ['editor']]);
})->with([SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::CHANGE_ON_ONE])->with('role storage');

it('leaves a role of the application under a number of its own, and none on a site in the bin', function (bool $perSite): void {
    keepRolesPerSite($perSite);
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $wholesale = applicationRole(null);
    $person = personWith(['editor', 'editor', 2 => $wholesale->name]);
    DB::table('model_has_roles')->insert(['role_id' => $wholesale->getKey(), 'model_type' => $person->getMorphClass(), 'model_id' => $person->getKey(), 'team_id' => 987654]);
    $this->sites[2]->delete();

    personPage($person)->callAction(onEverySite(SiteRoleActions::REMOVE_FROM_ALL))->assertNotified('Site access changed');
    $this->sites[2]->restore();

    expect(DB::table('model_has_roles')->where('model_id', $person->getKey())->whereNotNull('team_id')->pluck('team_id')->all())->toEqual([987654])
        ->and(opensPageOf($person, $this->sites[2]))->toBeFalse();
})->with('role storage');

it('leaves somebody who looks after every site as they are, the last one too', function (string $action, bool $perSite, bool $another): void {
    keepRolesPerSite($perSite);
    $owner = personWith(['account' => 'super_admin'], 'Owner');
    $person = $another ? personWith(['account' => 'super_admin', 0 => 'editor', 2 => 'editor']) : $owner;

    if (! $another) {
        DB::table('model_has_roles')->insert(['role_id' => roleIdOf('editor'), 'model_type' => $owner->getMorphClass(), 'model_id' => $owner->getKey(), 'team_id' => $this->sites[2]->getKey()]);
    }

    $this->sites[2]->forceDelete();
    test()->actingAs($owner);
    $before = storedRoles($person);
    $all = in_array($action, [SiteRoleActions::CHANGE_ON_ALL, SiteRoleActions::REMOVE_FROM_ALL], true);

    if ($all) {
        personPage($person)->assertDontSee('Remove from all sites')->assertDontSee('Change role on all sites');
        $roleId = $action === SiteRoleActions::CHANGE_ON_ALL ? roleIdOf('author') : null;
        expect(fn () => resolve(ChangeUserSiteAccessAction::class)->onAllSites($owner, $person, $roleId, PersonSiteRoles::seenBy($owner, $person)->fingerprint()))
            ->toThrow(ValidationException::class);
    } else {
        forgeRequest(personPage($person), $action, $this->sites[0]);
    }

    if ($all || ! $another) {
        expect(storedRoles($person))->toBe($before);
    }

    // Whatever was asked, they still look after every site and still get in.
    expect(storedRoles($person)['account'])->toContain('super_admin')
        ->and(resolve(UserAccess::class)->isGlobalAdministrator(Person::query()->whereKey($person->getKey())->sole()))->toBeTrue()
        ->and(opensPageOf($person, $this->sites[1]))->toBeTrue();
})->with('site role buttons')->with('role storage')->with(['another super admin' => [true], 'the only super admin' => [false]]);

it('says they can still sign in only when they can', function (bool $signsIn): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $person = personWith(['editor', 'editor']);

    if (! $signsIn) {
        DB::table('model_has_roles')->where('model_id', $person->getKey())->whereNull('team_id')->delete();
    }

    $page = personPage($person)->mountAction(onEverySite(SiteRoleActions::REMOVE_FROM_ALL))->assertMountedActionModalSee('will no longer be able to open Alpha and Beta.');

    $signsIn ? $page->assertMountedActionModalSee('They can still sign in') : $page->assertMountedActionModalDontSee('They can still sign in');
})->with(['with the sign-in role' => [true], 'without it' => [false]]);

it('does not offer a role made for one site as an account-wide role', function (): void {
    test()->actingAs(personWith(['account' => 'super_admin'], 'Owner'));
    $own = Role::query()->create(['name' => 'alpha_helper', 'guard_name' => 'web', 'team_id' => $this->sites[0]->getKey()]);
    $person = personWith(['editor']);

    personPage($person)
        ->assertFormFieldExists('roles', fn (CheckboxList $field): bool => ! array_key_exists($own->getKey(), $field->getOptions()) && array_key_exists(roleIdOf('editor'), $field->getOptions()))
        ->set('data.roles', [(string) $own->getKey()])
        ->call('save')
        ->assertHasFormErrors(['roles.0']);

    expect(storedRoles($person))->toBe(['account' => ['panel_user'], 'Alpha' => ['editor']]);
});
