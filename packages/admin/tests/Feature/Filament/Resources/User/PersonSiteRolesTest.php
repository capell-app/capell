<?php

declare(strict_types=1);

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
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Contracts\Permissions\UserAccess;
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
    $notice = 'this person can do everything these roles allow: ';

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
        ->set('mountedActions.0.data', ['role_id' => roleIdOf('editor')])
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
