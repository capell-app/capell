<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\RoleTemplates;
use Capell\Admin\Support\Users\RoleGrantGuard;
use Capell\Core\Actions\Install\GrantInstallUserAdminAccessAction;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

// Roles are given per site, as they are when Spatie teams are on.
beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    // Every permission the default roles name exists, so each seeded role holds its whole list.
    foreach (RoleTemplate::cases() as $template) {
        foreach (resolve(RoleTemplatePermissions::class)->permissionsFor($template) as $name) {
            Permission::findOrCreate($name, 'web');
        }
    }

    $this->site = Site::factory()->createOne();
    $this->other = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function superAdminActor(): User
{
    test()->actingAsAdmin();
    $actor = auth()->user();
    throw_unless($actor instanceof User, RuntimeException::class);

    return $actor;
}

function personWithRole(RolePreset $role, Site $site): User
{
    $actor = auth()->user() instanceof User ? auth()->user() : superAdminActor();
    $person = User::factory()->createOne();
    ApplyRoleTemplateAction::run($actor, $person, $role, $site);

    return reloaded($person);
}

/** The user read back with the sites their role rows name, as a real install's user model finds them. */
function reloaded(User $user): User
{
    $fresh = User::query()->whereKey($user->getKey())->firstOrFail();
    $fresh->assignedSiteIds = DB::table('model_has_roles')
        ->where('model_id', $user->getKey())
        ->whereNotNull('team_id')
        ->distinct()
        ->pluck('team_id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->values();

    return $fresh;
}

/** @return list<string> */
function heldOn(User $user, ?Site $site): array
{
    $names = PermissionTeamContext::run($site?->getKey(), fn (): array => resolve(UserAccess::class)->permissionNames(reloaded($user)) ?? [], $user);
    sort($names);

    return array_values(array_unique($names));
}

/** @return list<string> */
function listFor(RolePreset $role): array
{
    $names = resolve(RoleTemplatePermissions::class)->permissionsFor($role->template());
    sort($names);

    return array_values(array_unique($names));
}

function canOn(User $user, Site $site, string $ability, mixed $argument): bool
{
    return PermissionTeamContext::run($site->getKey(), fn (): bool => reloaded($user)->can($ability, $argument), $user);
}

it('gives each role exactly its permissions on its own site and nothing on another site', function (RolePreset $role): void {
    superAdminActor();
    $person = personWithRole($role, $this->site);

    expect(heldOn($person, $this->site))->toBe(listFor($role))
        ->and(heldOn($person, $this->other))->toBe([]);
})->with(RolePreset::cases());

it('draws the line between the roles: Author cannot publish, Editor cannot run the site, Administrator runs only its own', function (): void {
    superAdminActor();
    $author = personWithRole(RolePreset::Author, $this->site);
    $editor = personWithRole(RolePreset::Editor, $this->site);
    $administrator = personWithRole(RolePreset::Administrator, $this->site);
    $page = Page::factory()->for($this->site)->createOne();

    expect(canOn($author, $this->site, 'update', $page))->toBeTrue()
        ->and(heldOn($author, $this->site))->not->toContain(CapellPermission::PublishPage->name())
        ->not->toContain(CapellPermission::RollbackPage->name())
        ->and(heldOn($editor, $this->site))->toContain(CapellPermission::PublishPage->name(), CapellPermission::RollbackPage->name())
        ->and(canOn($editor, $this->site, 'update', $this->site))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'update', $this->site))->toBeTrue()
        ->and(canOn($administrator, $this->other, 'update', $this->other))->toBeFalse()
        ->and(heldOn($administrator, $this->site))->toContain(CapellPermission::ManageSitePermissions->name())
        ->not->toContain(CapellPermission::ManageExtensions->name())
        ->not->toContain(CapellPermission::ImpersonateUsers->name())
        ->not->toContain('Update:Blueprint');
});

it('keeps the Sites screen from Authors and Editors and shows an Administrator only their own site', function (): void {
    superAdminActor();
    $author = personWithRole(RolePreset::Author, $this->site);
    $editor = personWithRole(RolePreset::Editor, $this->site);
    $administrator = personWithRole(RolePreset::Administrator, $this->site);

    expect(canOn($author, $this->site, 'viewAny', Site::class))->toBeFalse()
        ->and(canOn($editor, $this->site, 'viewAny', Site::class))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'viewAny', Site::class))->toBeTrue();

    $this->actingAs($administrator);
    PermissionTeamContext::run($this->site->getKey(), function (): void {
        Livewire::test(ListSites::class)
            ->assertCanSeeTableRecords([$this->site])
            ->assertCanNotSeeTableRecords([$this->other]);
    }, $administrator);
});

it('shows Redirects in the sidebar to an Administrator but not to an Author or Editor', function (): void {
    superAdminActor();
    $author = personWithRole(RolePreset::Author, $this->site);
    $editor = personWithRole(RolePreset::Editor, $this->site);
    $administrator = personWithRole(RolePreset::Administrator, $this->site);

    $showsRedirects = function (User $person): bool {
        $this->actingAs($person);

        return PermissionTeamContext::run($this->site->getKey(), static fn (): bool => RedirectResource::shouldRegisterNavigation(), $person);
    };

    expect($showsRedirects($administrator))->toBeTrue()
        ->and($showsRedirects($author))->toBeFalse()
        ->and($showsRedirects($editor))->toBeFalse();
});

it('lets someone sign in to the admin with a default role alone', function (): void {
    superAdminActor();
    $person = personWithRole(RolePreset::Author, $this->site);

    $panel = Filament::getPanel('admin');
    throw_unless($panel instanceof Panel, RuntimeException::class);

    expect($person->canAccessPanel($panel))->toBeTrue();
});

it('refuses an Administrator who gives a role on a site that is not theirs, and writes nothing', function (): void {
    superAdminActor();
    $administrator = personWithRole(RolePreset::Administrator, $this->site);
    $person = User::factory()->createOne();

    expect(fn () => ApplyRoleTemplateAction::run($administrator, $person, RolePreset::Author, $this->other))->toThrow(AuthorizationException::class)
        ->and(DB::table('model_has_roles')->where('model_id', $person->getKey())->count())->toBe(0);
});

it("refuses someone who manages a site's people with a custom role from giving more than they hold", function (): void {
    $superAdmin = superAdminActor();
    $peopleManager = Role::findOrCreate('People manager', 'web');
    $peopleManager->syncPermissions([CapellPermission::ManageSitePermissions->name(), 'ViewAny:User', 'View:User']);

    $manager = User::factory()->createOne();
    PermissionTeamContext::run($this->site->getKey(), fn () => $manager->assignRole($peopleManager), $manager);
    $manager = reloaded($manager);
    $person = User::factory()->createOne();

    expect(canOn($manager, $this->site, 'managePermissions', $this->site))->toBeTrue()
        ->and(fn () => ApplyRoleTemplateAction::run($manager, $manager, RolePreset::Administrator, $this->site))->toThrow(AuthorizationException::class)
        ->and(fn () => ApplyRoleTemplateAction::run($manager, $person, RolePreset::Administrator, $this->site))->toThrow(AuthorizationException::class)
        ->and(fn () => ApplyRoleTemplateAction::run($manager, $person, RolePreset::Author, $this->site))->toThrow(AuthorizationException::class)
        ->and(heldOn($manager, $this->site))->not->toContain(CapellPermission::UpdateOwnSite->name())
        ->and(DB::table('model_has_roles')->where('model_id', $person->getKey())->count())->toBe(0);

    // An Administrator holds everything an Editor holds on the site, so passes the same check.
    $this->actingAs($superAdmin);
    $administrator = personWithRole(RolePreset::Administrator, $this->site);
    $guard = resolve(RoleGrantGuard::class);

    expect(PermissionTeamContext::run($this->site->getKey(), fn (): bool => $guard->canGrant($administrator, InviteUserAction::roleFor(RolePreset::Editor)), $administrator))->toBeTrue()
        ->and(PermissionTeamContext::run($this->site->getKey(), fn (): bool => $guard->canGrant($manager, InviteUserAction::roleFor(RolePreset::Author)), $manager))->toBeFalse();
});

it('stops an Administrator changing anyone who reaches a site they do not run, so they cannot reset their email or password', function (): void {
    $superAdmin = superAdminActor();
    $administrator = personWithRole(RolePreset::Administrator, $this->site);

    // Administrator here and on the other site.
    $wider = personWithRole(RolePreset::Administrator, $this->site);
    ApplyRoleTemplateAction::run($superAdmin, $wider, RolePreset::Author, $this->other);
    $wider = reloaded($wider);

    // An Author here who also holds a role on every site.
    $accountWide = personWithRole(RolePreset::Author, $this->site);
    $editorRole = InviteUserAction::roleFor(RolePreset::Editor);
    PermissionTeamContext::run(null, fn (): User => $accountWide->assignRole($editorRole), $accountWide);
    $accountWide = reloaded($accountWide);

    $local = personWithRole(RolePreset::Author, $this->site);

    expect($wider->assignedSiteIds->sort()->values()->all())->toBe([(int) $this->site->getKey(), (int) $this->other->getKey()])
        ->and(canOn($administrator, $this->site, 'update', $wider))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'delete', $wider))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'update', $accountWide))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'update', $local))->toBeTrue()
        ->and(canOn($administrator, $this->site, 'delete', $local))->toBeFalse();
});

it('stops an Administrator changing a super admin who shares their site', function (): void {
    $superAdmin = superAdminActor();
    // The super admin also writes on this site, so the two share it.
    ApplyRoleTemplateAction::run($superAdmin, $superAdmin, RolePreset::Author, $this->site);
    $superAdmin = reloaded($superAdmin);
    $administrator = personWithRole(RolePreset::Administrator, $this->site);

    expect($superAdmin->assignedSiteIds->all())->toBe([(int) $this->site->getKey()])
        ->and(canOn($administrator, $this->site, 'update', $superAdmin))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'delete', $superAdmin))->toBeFalse()
        ->and(canOn($administrator, $this->site, 'update', personWithRole(RolePreset::Author, $this->site)))->toBeTrue();
});

it('gives a role from the user page in one step, and always on a named site', function (): void {
    superAdminActor();
    $person = User::factory()->createOne();

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->callAction('giveRoleTemplate', ['role' => RolePreset::Editor->value])
        ->assertHasActionErrors(['site_id' => 'required']);

    expect(heldOn($person, $this->site))->toBe([]);

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->callAction('giveRoleTemplate', ['role' => RolePreset::Editor->value, 'site_id' => $this->site->getKey()])
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::role_presets.action.given'));

    expect(heldOn($person, $this->site))->toBe(listFor(RolePreset::Editor));
});

it('lets only a super admin switch the developer tools on', function (): void {
    superAdminActor();
    $administrator = personWithRole(RolePreset::Administrator, $this->site);
    $person = personWithRole(RolePreset::Author, $this->site);

    // An Administrator may edit their own account, but cannot give themselves the developer tools.
    $this->actingAs($administrator);
    PermissionTeamContext::run($this->site->getKey(), function () use ($administrator): void {
        Livewire::test(EditUser::class, ['record' => $administrator->getKey()])
            ->assertOk()
            ->assertFormFieldIsHidden(DeveloperTools::COLUMN)
            ->fillForm([DeveloperTools::COLUMN => true])
            ->call('save');
    }, $administrator);

    expect(DeveloperTools::switchedOnFor($administrator->fresh()))->toBeFalse();

    superAdminActor();
    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->assertFormFieldIsVisible(DeveloperTools::COLUMN)
        ->fillForm([DeveloperTools::COLUMN => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DeveloperTools::switchedOnFor($person->fresh()))->toBeTrue()
        ->and(DeveloperTools::shownTo($person->fresh()))->toBeTrue()
        ->and(DeveloperTools::shownTo($administrator->fresh()))->toBeFalse();
});

it('switches the developer tools on for the first user on a fresh install and off for everyone added later', function (): void {
    $first = User::factory()->createOne();
    GrantInstallUserAdminAccessAction::run($first, new NullProgressReporter);

    superAdminActor();
    $later = personWithRole(RolePreset::Administrator, $this->site);

    expect(DeveloperTools::switchedOnFor($first->fresh()))->toBeTrue()
        ->and(DeveloperTools::switchedOnFor($later))->toBeFalse()
        ->and(DeveloperTools::switchedOnFor(User::factory()->createOne()->fresh()))->toBeFalse();
});

it('shows the permission grid only for a custom role and keeps a default role as it is when saved', function (): void {
    superAdminActor();
    personWithRole(RolePreset::Editor, $this->site);
    $editorRole = Role::query()->where('name', RolePreset::Editor->roleName())->firstOrFail();
    $before = $editorRole->permissions()->pluck('name')->sort()->values()->all();
    $custom = Role::findOrCreate('Newsletter writer', 'web');

    Livewire::test(EditRole::class, ['record' => $editorRole->getKey()])
        ->assertSee(__('capell-admin::role_presets.custom_hint'))
        ->assertDontSee(__('capell-admin::role_editor.search_placeholder'))
        ->assertActionHidden('delete')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($editorRole->refresh()->permissions()->pluck('name')->sort()->values()->all())->toBe($before);

    Livewire::test(EditRole::class, ['record' => $custom->getKey()])
        ->assertDontSee(__('capell-admin::role_presets.custom_hint'))
        ->assertSee(__('capell-admin::role_editor.search_placeholder'))
        ->assertActionVisible('delete');
});

it('says in plain words what each role can do', function (): void {
    superAdminActor();

    Livewire::test(RoleTemplates::class)
        ->assertOk()
        ->assertSee(__('capell-admin::role_presets.page_title'))
        ->assertSee(RolePreset::Author->label())
        ->assertSee(RolePreset::Editor->description())
        ->assertSee(__('capell-admin::role_presets.administrator.can.people'))
        ->assertSee(__('capell-admin::role_presets.administrator.cannot.other_sites'));
});

it('lets everyone who may create pages copy them', function (RolePreset $preset): void {
    superAdminActor();
    $person = personWithRole($preset, $this->site);
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    $this->actingAs($person);

    PermissionTeamContext::run($this->site->getKey(), function () use ($person, $page): void {
        expect($person->can('create', Page::class))->toBeTrue()
            ->and($person->can('replicate', $page))->toBeTrue();
    }, $person);
})->with([RolePreset::Author, RolePreset::Editor, RolePreset::Administrator]);

it('refuses a copy onto a site the person may not edit', function (): void {
    superAdminActor();
    $person = personWithRole(RolePreset::Author, $this->site);
    $page = Page::factory()->createOne(['site_id' => $this->site->id]);
    $this->actingAs($person);

    expect(fn (): Page => ReplicatePageAction::run($page, ['site_id' => $this->other->id]))->toThrow(AuthorizationException::class)
        ->and(Page::query()->where('site_id', $this->other->id)->exists())->toBeFalse();
});
