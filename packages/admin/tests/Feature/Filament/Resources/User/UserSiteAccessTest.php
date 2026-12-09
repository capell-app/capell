<?php

declare(strict_types=1);

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Resources\Users\Pages\CreateUser;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('user');

function signedInUser(): Illuminate\Foundation\Auth\User
{
    $user = auth()->user();

    throw_unless($user instanceof Illuminate\Foundation\Auth\User, RuntimeException::class);

    return $user;
}

/** A user model that can hold roles on a site, as a host's does. */
function siteRoleHolder(): RealSiteScopedAdminResourceUser
{
    return RealSiteScopedAdminResourceUser::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
}

/** @return array<int, int> */
function siteRoleRows(User $user, Site $site): array
{
    return DB::table('model_has_roles')
        ->where('model_id', $user->getKey())
        ->where('team_id', $site->getKey())
        ->pluck('role_id')
        ->map(intval(...))
        ->values()
        ->all();
}

it('names each role in plain words and says what it allows, on the create form', function (): void {
    test()->actingAsAdmin();
    Role::findOrCreate('workspace_reviewer');

    Livewire::test(CreateUser::class)
        ->assertSee('Workspace reviewer')
        ->assertSee(__('capell-admin::roles.workspace_reviewer.description'))
        ->assertDontSee('workspace_reviewer')
        ->assertSee(__('capell-admin::generic.user_password_info_create'))
        ->assertDontSee('Leave blank');
});

it('requires a password when creating a user from the users list', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListUsers::class)
        ->mountAction(CreateAction::class)
        ->assertMountedActionModalSee(__('capell-admin::generic.user_password_info_create'))
        ->assertMountedActionModalDontSee('Leave blank')
        ->setActionData(['name' => 'No Password', 'email' => 'no-password@example.com'])
        ->callMountedAction()
        ->assertHasActionErrors(['password' => 'required']);

    expect(User::query()->where('email', 'no-password@example.com')->exists())->toBeFalse();
});

it('gives site access while creating the user', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $editor = Role::findOrCreate('editor');

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Site Editor',
            'email' => 'site-editor@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'roles' => [],
            'site_access' => [['site_id' => $site->getKey(), 'role_ids' => [$editor->getKey()]]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::query()->where('email', 'site-editor@example.com')->firstOrFail();

    expect(siteRoleRows($created, $site))->toBe([$editor->getKey()]);
});

it('gives site access from the user page and keeps what the site already granted', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $editor = Role::findOrCreate('editor');
    $reviewer = Role::findOrCreate('workspace_reviewer');
    $existing = siteRoleHolder();
    GrantUserSiteAccessAction::run(signedInUser(), $existing, [['site_id' => $site->getKey(), 'role_ids' => [$editor->getKey()]]]);
    $person = siteRoleHolder();

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->callAction('giveSiteAccess', ['site_access' => [['site_id' => $site->getKey(), 'role_ids' => [$reviewer->getKey()]]]])
        ->assertNotified(__('capell-admin::site_permissions.access_given'));

    expect(siteRoleRows($person, $site))->toBe([$reviewer->getKey()])
        ->and(siteRoleRows($existing, $site))->toBe([$editor->getKey()]);
});

it('warns that an account-wide role stops applying on a site once a site role is given', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $person = siteRoleHolder();
    $person->assignGlobalRole('editor');

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->mountAction('giveSiteAccess')
        ->assertSchemaComponentVisible('accountWideNotice', 'mountedActionSchema0');

    $withoutGlobalRole = siteRoleHolder();

    Livewire::test(EditUser::class, ['record' => $withoutGlobalRole->getKey()])
        ->mountAction('giveSiteAccess')
        ->assertSchemaComponentHidden('accountWideNotice', 'mountedActionSchema0');
});

it('flags the same trap in the site permissions review', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $reviewer = Role::findOrCreate('workspace_reviewer');
    $person = siteRoleHolder();
    $person->assignGlobalRole('editor');

    $review = resolve(SyncSitePermissionsAction::class)->review(
        signedInUser(),
        $site,
        SyncSitePermissionsData::fromArray(['assignments' => [['user_id' => $person->getKey(), 'role_ids' => [$reviewer->getKey()]]]]),
    );

    expect($review->additions)->toHaveCount(1)
        ->and($review->additions[0]->accountWideRoles)->toBe(['editor']);
});

it('refuses to give site access to someone who may not manage that site, and writes nothing', function (): void {
    $site = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $editor = Role::findOrCreate('editor');
    $actor = test()->createUser();
    $person = test()->createUser();

    expect(fn () => GrantUserSiteAccessAction::run($actor, $person, [
        ['site_id' => $site->getKey(), 'role_ids' => [$editor->getKey()]],
        ['site_id' => $other->getKey(), 'role_ids' => [$editor->getKey()]],
    ]))->toThrow(AuthorizationException::class);

    expect(DB::table('model_has_roles')->where('model_id', $person->getKey())->whereNotNull('team_id')->count())->toBe(0);
});

it('limits an invited person to the chosen sites instead of giving an account-wide role', function (): void {
    Notification::fake();
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $other = Site::factory()->createOne();

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->assertSchemaComponentExists('site_ids', 'mountedActionSchema0')
        ->unmountAction()
        ->callAction('inviteUser', [
            'name' => 'Site Client',
            'email' => 'site-client@example.test',
            'preset' => RolePreset::ClientEditor->value,
            'site_ids' => [$site->getKey()],
        ])
        ->assertHasNoActionErrors();

    $invitee = User::query()->where('email', 'site-client@example.test')->firstOrFail();
    $role = InviteUserAction::roleFor(RolePreset::ClientEditor);

    expect(siteRoleRows($invitee, $site))->toBe([(int) $role->getKey()])
        ->and(siteRoleRows($invitee, $other))->toBe([])
        ->and(DB::table('model_has_roles')->where('model_id', $invitee->getKey())->where('role_id', $role->getKey())->whereNull('team_id')->exists())->toBeFalse();
});

it('still gives an invited person the role on every site when no sites are chosen', function (): void {
    Notification::fake();
    test()->actingAsAdmin();

    Livewire::test(ListUsers::class)->callAction('inviteUser', [
        'name' => 'Everywhere Client',
        'email' => 'everywhere@example.test',
        'preset' => RolePreset::ClientEditor->value,
    ])->assertHasNoActionErrors();

    $invitee = User::query()->where('email', 'everywhere@example.test')->firstOrFail();
    $role = InviteUserAction::roleFor(RolePreset::ClientEditor);

    expect(DB::table('model_has_roles')->where('model_id', $invitee->getKey())->where('role_id', $role->getKey())->whereNull('team_id')->exists())->toBeTrue();
});
