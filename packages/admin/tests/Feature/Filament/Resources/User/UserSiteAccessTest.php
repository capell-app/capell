<?php

declare(strict_types=1);

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('user');

// An install creates the default roles, and drawing a screen does not.
beforeEach(fn (): mixed => SeedRolePresetRolesAction::run());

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

/** The signed-in super admin, on an install whose user model reads site roles. */
function actingAsAdminOfRealUsers(): void
{
    config(['auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $admin = siteRoleHolder();
    $admin->assignGlobalRole('super_admin');

    test()->actingAs($admin);
}

/** Gives a role on a site the way the admin does. */
function giveRoleOnSite(User $user, Site $site, string $role): void
{
    GrantUserSiteAccessAction::run(signedInUser(), $user, [['site_id' => $site->getKey(), 'role_ids' => [(int) Role::findOrCreate($role)->getKey()]]]);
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

it('adds people only by inviting them, so nobody sets a password for someone else', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListUsers::class)
        ->assertActionVisible('inviteUser')
        ->assertActionDoesNotExist('create');

    expect(UserResource::hasPage('create'))->toBeFalse();
});

it('shows one line per role in the invite box, with the lists behind See what they can do', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->assertMountedActionModalSee(__('capell-admin::invitations.form.see_what_they_can_do'))
        ->assertMountedActionModalSee('<details', escape: false);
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
            'preset' => RolePreset::Editor->value,
            'site_ids' => [$site->getKey()],
        ])
        ->assertHasNoActionErrors();

    $invitee = User::query()->where('email', 'site-client@example.test')->firstOrFail();
    $role = InviteUserAction::roleFor(RolePreset::Editor);

    expect(siteRoleRows($invitee, $site))->toBe([(int) $role->getKey()])
        ->and(siteRoleRows($invitee, $other))->toBe([])
        ->and(DB::table('model_has_roles')->where('model_id', $invitee->getKey())->where('role_id', $role->getKey())->whereNull('team_id')->exists())->toBeFalse();
});

it("keeps an invited person's role on the account while there is no site to give it on", function (): void {
    Notification::fake();
    test()->actingAsAdmin();

    Livewire::test(ListUsers::class)->callAction('inviteUser', [
        'name' => 'Everywhere Client',
        'email' => 'everywhere@example.test',
        'preset' => RolePreset::Editor->value,
    ])->assertHasNoActionErrors();

    $invitee = User::query()->where('email', 'everywhere@example.test')->firstOrFail();
    $role = InviteUserAction::roleFor(RolePreset::Editor);

    expect(DB::table('model_has_roles')->where('model_id', $invitee->getKey())->where('role_id', $role->getKey())->whereNull('team_id')->exists())->toBeTrue();
});

it('says in the invite box that an empty field means the sites there are now', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->assertMountedActionModalSee('Leave empty for all the sites you have now. Sites you make later are not included.');
});

it('shows on the list who holds a role but cannot open any site', function (): void {
    actingAsAdminOfRealUsers();
    $site = Site::factory()->createOne();
    $deleted = Site::factory()->createOne();
    $says = 'Cannot open any site yet';

    $accountWide = siteRoleHolder();
    $accountWide->assignGlobalRole('editor');

    $onDeletedSite = siteRoleHolder();
    giveRoleOnSite($onDeletedSite, $deleted, 'editor');
    $deleted->delete();
    $withSite = siteRoleHolder();
    $withSite->assignGlobalRole('editor');
    giveRoleOnSite($withSite, $site, 'editor');
    $signInOnly = siteRoleHolder();
    $signInOnly->assignGlobalRole('panel_user');

    $superAdmin = siteRoleHolder();
    $superAdmin->assignGlobalRole('super_admin');
    $superAdmin->assignGlobalRole('editor');

    Livewire::test(ListUsers::class)
        ->assertTableColumnHasDescription('account_status', $says, $accountWide)
        ->assertTableColumnHasDescription('account_status', $says, $onDeletedSite)
        ->assertTableColumnDoesNotHaveDescription('account_status', $says, $withSite)
        ->assertTableColumnDoesNotHaveDescription('account_status', $says, $signInOnly)
        ->assertTableColumnDoesNotHaveDescription('account_status', $says, $superAdmin);
});

it('names a role held on several sites once', function (): void {
    actingAsAdminOfRealUsers();
    $person = siteRoleHolder();
    $person->assignGlobalRole('editor');
    foreach (Site::factory()->count(2)->create() as $site) {
        giveRoleOnSite($person, $site, 'editor');
    }

    expect(resolve(UserAccess::class)->roleNames($person->fresh()))->toHaveCount(3);

    Livewire::test(ListUsers::class)->assertTableColumnStateSet('roles.name', ['editor'], $person);
});

it('opens the page of someone with a role but no site by saying so, with Give site access as the way out', function (): void {
    actingAsAdminOfRealUsers();
    $site = Site::factory()->createOne();
    $editor = Role::findOrCreate('editor');
    $person = siteRoleHolder();
    $person->assignGlobalRole('editor');

    $button = TestAction::make('giveSiteAccess')->schemaComponent('noSiteYet');

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->assertSee('Cannot open any site yet')
        ->assertDontSee('apply across the whole account')
        ->assertActionVisible($button)
        ->assertActionHasColor($button, 'primary')
        ->callAction($button, ['site_access' => [['site_id' => $site->getKey(), 'role_ids' => [$editor->getKey()]]]])
        ->assertNotified(__('capell-admin::site_permissions.access_given'))
        ->assertDontSee('Cannot open any site yet');

    expect(siteRoleRows($person, $site))->toBe([$editor->getKey()]);
});

it('keeps the page of anyone else as it was', function (string $who): void {
    actingAsAdminOfRealUsers();
    $site = Site::factory()->createOne();
    $person = siteRoleHolder();

    match ($who) {
        'has a site' => giveRoleOnSite($person, $site, 'editor'),
        'super admin' => $person->assignGlobalRole('super_admin'),
        default => null,
    };

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->assertOk()
        ->assertDontSee('Cannot open any site yet');
})->with(['has a site', 'super admin', 'no role']);

it('keeps the role on every site when the page of someone invited to all of them is saved', function (): void {
    Notification::fake();
    actingAsAdminOfRealUsers();
    $sites = Site::factory()->count(2)->create();
    $person = InviteUserAction::run(new UserInvitationData('Everywhere', 'everywhere@example.test', RolePreset::Editor), signedInUser());
    $rows = fn (): array => DB::table('model_has_roles')->where('model_id', $person->getKey())->orderBy('team_id')->orderBy('role_id')->get(['role_id', 'team_id'])->map(fn (object $row): array => (array) $row)->all();
    $before = $rows();

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->fillForm(['name' => 'Everywhere Person'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($person->refresh()->getAttribute('name'))->toBe('Everywhere Person')
        ->and(array_filter(array_column($before, 'team_id')))->toHaveCount($sites->count())
        ->and($rows())->toBe($before);
});
