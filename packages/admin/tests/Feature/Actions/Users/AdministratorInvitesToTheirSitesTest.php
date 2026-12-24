<?php

declare(strict_types=1);

use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Notifications\UserInvitationNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

// Everything here holds whether each site has its own roles or roles apply everywhere.
dataset('role scopes', ['roles apply everywhere' => [false], 'roles apply per site' => [true]]);

beforeEach(function (): void {
    config([
        'filament-shield.panel_user.enabled' => true,
        'auth.providers.users.model' => Person::class,
    ]);

    // Every permission the default roles name exists, so each role holds its whole list, as on a real install.
    foreach (RoleTemplate::cases() as $template) {
        foreach (resolve(RoleTemplatePermissions::class)->permissionsFor($template) as $name) {
            Permission::findOrCreate($name, 'web');
        }
    }

    SeedDefaultRolesAction::run();
    Notification::fake();

    $this->mine = Site::factory()->createOne(['name' => 'Mine']);
    $this->alsoMine = Site::factory()->createOne(['name' => 'Also mine']);
    $this->notMine = Site::factory()->createOne(['name' => 'Not mine']);
});

afterEach(function (): void {
    auth()->logout();
    inviterRoleScope(false);
});

function inviterRoleScope(bool $perSite, ?Site $selected = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $selected?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

/** @param  array<int, string>  $rolesBySite  site id => role name */
function personOn(array $rolesBySite, string $email): Person
{
    $person = Person::query()->whereKey(test()->createUser(['email' => $email])->getKey())->firstOrFail();

    foreach ($rolesBySite as $siteId => $role) {
        DB::table('model_has_roles')->insert([
            'role_id' => Role::findByName($role)->getKey(),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => $siteId,
        ]);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return $person;
}

function administratorOn(Site ...$sites): Person
{
    return personOn(array_fill_keys(array_map(static fn (Site $site): int => (int) $site->getKey(), $sites), RolePreset::Administrator->roleName()), 'administrator@example.test');
}

/** @param  list<int>  $siteIds */
function sendInvitation(Person $inviter, array $siteIds, RolePreset $preset = RolePreset::Editor, string $email = 'colleague@example.test'): Person
{
    InviteUserAction::run(new UserInvitationData('New Colleague', $email, $preset, $siteIds), $inviter);

    return Person::query()->where('email', $email)->firstOrFail();
}

/** @return list<array{model_id: int, role_id: int, team_id: int|null}> */
function rolesHeldByAnyone(): array
{
    return array_values(DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->orderBy('team_id')
        ->get(['model_id', 'role_id', 'team_id'])
        ->map(static fn (object $row): array => ['model_id' => (int) $row->model_id, 'role_id' => (int) $row->role_id, 'team_id' => $row->team_id === null ? null : (int) $row->team_id])
        ->all());
}

/** @return list<int> */
function sitesOf(Person $person): array
{
    $siteIds = SiteAccess::forActor($person, acrossAssignedSites: true)->allowedSiteIds() ?? [];
    sort($siteIds);

    return $siteIds;
}

function expectNothingSent(Closure $attempt): void
{
    $people = Person::query()->count();
    $roles = rolesHeldByAnyone();

    expect($attempt)->toThrow(AuthorizationException::class)
        ->and(Person::query()->count())->toBe($people)
        ->and(rolesHeldByAnyone())->toBe($roles);
    Notification::assertNothingSent();
}

it('lets an administrator invite someone to their site from the users list, and offers no other site', function (bool $perSite): void {
    $inviter = administratorOn($this->mine);
    inviterRoleScope($perSite, $this->mine);
    test()->actingAs($inviter);

    Livewire::test(ListUsers::class)
        ->assertActionVisible('inviteUser')
        ->mountAction('inviteUser')
        ->assertFormFieldExists('site_ids', fn (Select $field): bool => $field->getOptions() === [(int) $this->mine->getKey() => 'Mine'] && $field->isRequired())
        ->assertActionDataSet(['site_ids' => [(int) $this->mine->getKey()]])
        ->fillForm(['name' => 'New Colleague', 'email' => 'colleague@example.test', 'preset' => RolePreset::Editor->value])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $invitee = Person::query()->where('email', 'colleague@example.test')->firstOrFail();

    expect(sitesOf($invitee))->toBe([(int) $this->mine->getKey()])
        ->and($invitee->hasGlobalRole(RolePreset::Editor->roleName()))->toBeFalse();
    Notification::assertSentTo($invitee, UserInvitationNotification::class, fn (UserInvitationNotification $notification): bool => $notification->toMail($invitee)->subject === 'You have been invited to edit Mine');
})->with('role scopes');

it('lets an administrator of two sites choose either or both, whichever is selected, and asks them to choose', function (bool $perSite): void {
    $inviter = administratorOn($this->mine, $this->alsoMine);
    inviterRoleScope($perSite, $this->mine);
    test()->actingAs($inviter);

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->assertFormFieldExists('site_ids', fn (Select $field): bool => array_values($field->getOptions()) === ['Also mine', 'Mine'])
        ->fillForm(['name' => 'New Colleague', 'email' => 'colleague@example.test', 'preset' => RolePreset::Editor->value])
        ->callMountedAction()
        ->assertHasActionErrors(['site_ids' => 'required']);
    Notification::assertNothingSent();

    expect(sitesOf(sendInvitation($inviter, [(int) $this->alsoMine->getKey()], email: 'one@example.test')))->toBe([(int) $this->alsoMine->getKey()])
        ->and(sitesOf(sendInvitation($inviter, [(int) $this->mine->getKey(), (int) $this->alsoMine->getKey()], email: 'both@example.test')))->toBe([(int) $this->mine->getKey(), (int) $this->alsoMine->getKey()]);
})->with('role scopes');

it('refuses every site the administrator does not look after, and a request that names none', function (bool $perSite, array $names): void {
    $inviter = administratorOn($this->mine);
    inviterRoleScope($perSite, $this->mine);
    $siteIds = array_values(array_map(fn (mixed $name): int => is_int($name) ? $name : (int) $this->{$name}->getKey(), $names));

    expectNothingSent(fn (): Person => sendInvitation($inviter, $siteIds));
})->with('role scopes')->with([
    'all sites' => [[]],
    'another site' => [['notMine']],
    'their own and another site' => [['mine', 'notMine']],
    'a site that does not exist' => [[999999]],
]);

it('sends nothing when the form comes back with a site that was not offered', function (bool $perSite, bool $namesAnother): void {
    $inviter = administratorOn($this->mine);
    inviterRoleScope($perSite, $this->mine);
    test()->actingAs($inviter);
    $before = rolesHeldByAnyone();

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->set('mountedActions.0.data', [
            'name' => 'New Colleague',
            'email' => 'colleague@example.test',
            'preset' => RolePreset::Editor->value,
            'site_ids' => $namesAnother ? [$this->notMine->getKey()] : [],
        ])
        ->callMountedAction()
        ->assertHasActionErrors([$namesAnother ? 'site_ids.0' : 'site_ids']);

    expect(rolesHeldByAnyone())->toBe($before);
    Notification::assertNothingSent();
})->with('role scopes')->with(['another site' => [true], 'no site' => [false]]);

it('offers and accepts only roles that allow no more than the inviter may do there', function (bool $perSite): void {
    // A role of the owner's own: an editor who may also bring people in.
    $lead = Role::findOrCreate('team_lead', 'web');
    $lead->syncPermissions([
        ...Role::findByName(RolePreset::Editor->roleName())->permissions->pluck('name')->all(),
        'ViewAny:User', 'View:User', 'Create:User', CapellPermission::ManageSitePermissions->name(),
    ]);
    $inviter = personOn([(int) $this->mine->getKey() => 'team_lead'], 'lead@example.test');
    inviterRoleScope($perSite, $this->mine);
    test()->actingAs($inviter);

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->assertFormFieldExists('preset', fn (Radio $field): bool => array_key_exists(RolePreset::Editor->value, $field->getOptions()) && ! array_key_exists(RolePreset::Administrator->value, $field->getOptions()));

    expectNothingSent(fn (): Person => sendInvitation($inviter, [(int) $this->mine->getKey()], RolePreset::Administrator));
    expect(sitesOf(sendInvitation($inviter, [(int) $this->mine->getKey()])))->toBe([(int) $this->mine->getKey()]);
})->with('role scopes');

it('goes by the role held on each site, so a site where the inviter only edits is neither offered nor accepted', function (): void {
    $inviter = personOn([
        (int) $this->mine->getKey() => RolePreset::Administrator->roleName(),
        (int) $this->alsoMine->getKey() => RolePreset::Editor->roleName(),
    ], 'administrator@example.test');
    inviterRoleScope(true, $this->mine);

    expect(InviteUserAction::siteOptionsFor($inviter, RolePreset::Editor))->toBe([(int) $this->mine->getKey() => 'Mine']);
    expectNothingSent(fn (): Person => sendInvitation($inviter, [(int) $this->alsoMine->getKey()]));
});

it('leaves someone who already has an account elsewhere as they are, and says nothing about them', function (bool $perSite): void {
    $inviter = administratorOn($this->mine);
    personOn([(int) $this->notMine->getKey() => RolePreset::Editor->roleName()], 'elsewhere@example.test');
    personOn([(int) $this->mine->getKey() => RolePreset::Editor->roleName()], 'here@example.test');
    inviterRoleScope($perSite, $this->mine);
    $before = rolesHeldByAnyone();
    $answerFor = function (string $email) use ($inviter): string {
        try {
            sendInvitation($inviter, [(int) $this->mine->getKey()], email: $email);
        } catch (ValidationException $validationException) {
            return $validationException->getMessage();
        }

        return 'invited';
    };

    expect($answerFor('Elsewhere@example.test'))->toBe(__('capell-admin::invitations.validation.email_unavailable'))
        ->and($answerFor('here@example.test'))->toBe(__('capell-admin::invitations.validation.email_taken'))
        ->and(rolesHeldByAnyone())->toBe($before);
    Notification::assertNothingSent();
})->with('role scopes');

it('lets the administrator send their invitation again, but not one that reaches a site they do not look after', function (bool $perSite): void {
    $inviter = administratorOn($this->mine);
    inviterRoleScope($perSite, $this->mine);
    $invitee = sendInvitation($inviter, [(int) $this->mine->getKey()]);
    Notification::fake();

    expect(ResendUserInvitationAction::canResend($invitee->refresh(), $inviter))->toBeTrue();
    ResendUserInvitationAction::run($invitee, $inviter);
    Notification::assertSentToTimes($invitee, UserInvitationNotification::class, 1);

    $owner = personOn([], 'owner@example.test');
    $owner->assignGlobalRole('super_admin');
    GrantUserSiteAccessAction::run($owner, $invitee, [['site_id' => $this->notMine->getKey(), 'role_ids' => [(int) Role::findByName(RolePreset::Author->roleName())->getKey()]]]);

    expect(ResendUserInvitationAction::canResend($invitee->refresh(), $inviter))->toBeFalse();
    // A super admin's roles belong to no site, so none is selected for them.
    inviterRoleScope($perSite);
    expect(ResendUserInvitationAction::canResend($invitee->refresh(), $owner))->toBeTrue();
})->with('role scopes');

it('still refuses to put an account that already existed on the administrator’s site', function (): void {
    $inviter = administratorOn($this->mine);
    $stranger = personOn([(int) $this->notMine->getKey() => RolePreset::Editor->roleName()], 'elsewhere@example.test');
    $grant = [['site_id' => $this->mine->getKey(), 'role_ids' => [(int) Role::findByName(RolePreset::Editor->roleName())->getKey()]]];

    expect(fn () => GrantUserSiteAccessAction::run($inviter, $stranger, $grant, newAccount: true))->toThrow(ValidationException::class)
        ->and(sitesOf($stranger))->toBe([(int) $this->notMine->getKey()]);
});

it('lets nobody invite inside an application’s own panel, whichever sites they work on', function (bool $everySite): void {
    $inviter = $everySite ? personOn([], 'owner@example.test') : administratorOn($this->mine);

    if ($everySite) {
        $inviter->assignGlobalRole('super_admin');
    }

    $pending = personOn([(int) $this->mine->getKey() => RolePreset::Author->roleName()], 'pending@example.test');
    InvitationPasswordBroker::broker()->createToken($pending);

    expect(InviteUserAction::canInvite($inviter))->toBeTrue();

    // The application's own rules let this person create accounts, and Capell's role is held on every site or on one.
    Gate::policy(Person::class, (new class
    {
        public function create(): bool
        {
            return true;
        }

        public function update(): bool
        {
            return true;
        }
    })::class);
    config(['capell.install.mode' => InstallMode::Embedded->value]);
    $inviter->forceFill([DeveloperTools::COLUMN => $everySite])->save();
    $access = resolve(EmbeddedUserAccess::class);
    $everySite ? $access->assignGlobally($inviter, RoleTemplate::Administrator->value) : $access->assignOnSite($inviter, $this->mine, RoleTemplate::Administrator->value);
    $people = Person::query()->count();

    expect(InviteUserAction::reachesEverySite($inviter))->toBe($everySite)
        ->and(InviteUserAction::canInvite($inviter))->toBeFalse()
        ->and(InviteUserAction::administeredSites($inviter))->toBeEmpty()
        ->and(InviteUserAction::grantablePresets($inviter))->toBe([])
        ->and(InviteUserAction::hasGrantablePreset($inviter))->toBeFalse()
        ->and(ResendUserInvitationAction::canResend($pending->refresh(), $inviter))->toBeFalse()
        ->and(fn (): mixed => InviteUserAction::run(new UserInvitationData('New Colleague', 'new@example.test', RolePreset::Author, []), $inviter))->toThrow(AuthorizationException::class)
        ->and(Person::query()->count())->toBe($people);

    Notification::assertNothingSent();
})->with(['every site' => [true], 'one site' => [false]]);
