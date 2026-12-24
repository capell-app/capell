<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\AcceptUserInvitationAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Notifications\UserInvitationNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    config([
        // Real installs admit people to the panel through Shield's panel user role, and their user model reads site roles.
        'filament-shield.panel_user.enabled' => true,
        'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class,
    ]);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
    Notification::fake();

    $this->first = Site::factory()->createOne();
    $this->second = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    siteRolesPerTeam(false);
});

function siteRolesPerTeam(bool $enabled): void
{
    config(['permission.teams' => $enabled]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $enabled;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

/** @param list<int> $siteIds */
function invite(Authenticatable $actor, array $siteIds = [], RolePreset $preset = RolePreset::Editor): RealSiteScopedAdminResourceUser
{
    InviteUserAction::run(new UserInvitationData('New Colleague', 'colleague@example.test', $preset, $siteIds), $actor);

    return invitedColleague() ?? throw new RuntimeException('No account was created.');
}

function invitedColleague(): ?RealSiteScopedAdminResourceUser
{
    return RealSiteScopedAdminResourceUser::query()->where('email', 'colleague@example.test')->first();
}

/** @return list<int> the sites this person can work on, as the admin decides it */
function openSiteIds(RealSiteScopedAdminResourceUser $user): array
{
    $siteIds = SiteAccess::forActor($user, acrossAssignedSites: true)->allowedSiteIds() ?? [];
    sort($siteIds);

    return $siteIds;
}

/** @return list<array{model_id: int, role: string, team_id: int|null}> every role anyone holds, and where */
function everyRoleRow(): array
{
    return array_values(DB::table('model_has_roles')
        ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->orderBy('model_id')->orderBy('roles.name')->orderBy('model_has_roles.team_id')
        ->get(['model_id', 'roles.name', 'model_has_roles.team_id'])
        ->map(fn (object $row): array => [
            'model_id' => (int) $row->model_id,
            'role' => (string) $row->name,
            'team_id' => $row->team_id === null ? null : (int) $row->team_id,
        ])
        ->all());
}

function plainAccount(): RealSiteScopedAdminResourceUser
{
    return RealSiteScopedAdminResourceUser::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
}

function globalInviter(): RealSiteScopedAdminResourceUser
{
    $user = plainAccount();
    $user->assignGlobalRole('super_admin');

    return $user;
}

/** An administrator of one site who may also create users and give access to that site. */
function administratorOf(Site $site): RealSiteScopedAdminResourceUser
{
    $user = plainAccount();
    $administrator = InviteUserAction::roleFor(RolePreset::Administrator);
    foreach (['ViewAny:User', 'Create:User', CapellPermission::ManageSitePermissions->name()] as $permission) {
        $administrator->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    GrantUserSiteAccessAction::run(globalInviter(), $user, [['site_id' => $site->getKey(), 'role_ids' => [(int) $administrator->getKey()]]]);

    return $user->refresh();
}

it('lets someone invited without choosing sites sign in and open pages on every site there is, but not on a site made later', function (bool $teams): void {
    siteRolesPerTeam($teams);
    $firstPage = Page::factory()->for($this->first)->createOne();
    $secondPage = Page::factory()->for($this->second)->createOne();

    $invitee = invite(globalInviter());
    $later = Site::factory()->createOne();
    $laterPage = Page::factory()->for($later)->createOne();

    $url = '';
    Notification::assertSentTo($invitee, UserInvitationNotification::class, function (UserInvitationNotification $notification) use ($invitee, &$url): bool {
        $url = (string) $notification->toMail($invitee)->actionUrl;

        return true;
    });
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $token = $query['token'] ?? null;
    expect($token)->toBeString();
    AcceptUserInvitationAction::run('colleague@example.test', is_string($token) ? $token : '', 'a-long-new-password');

    // Accepting after the later site was made still gives only the sites there were when it was sent.
    expect(openSiteIds($invitee))->toBe([(int) $this->first->getKey(), (int) $this->second->getKey()]);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->actingAs($invitee->refresh());

    // `site` is what the site switcher adds; with roles per site it picks whose roles apply.
    $open = fn (Page $page): int => test()->get(PageResource::getUrl('edit', ['record' => $page, 'site' => $page->site_id]))->status();

    expect($open($firstPage))->toBe(200)
        ->and($open($secondPage))->toBe(200)
        ->and($open($laterPage))->toBeIn([403, 404]);
})->with(['roles apply everywhere' => [false], 'roles apply per site' => [true]]);

it('gives the role on each site and never on the whole account', function (RolePreset $preset): void {
    $role = $preset->roleName();
    $invitee = invite(globalInviter(), preset: $preset);

    $given = array_values(array_filter(everyRoleRow(), fn (array $row): bool => $row['model_id'] === (int) $invitee->getKey() && $row['role'] === $role));

    expect(array_column($given, 'team_id'))->toBe([(int) $this->first->getKey(), (int) $this->second->getKey()])
        ->and(SiteAccess::forActor($invitee)->isGlobal())->toBeFalse();
})->with(RolePreset::cases());

it('leaves a deleted site out', function (): void {
    $this->second->delete();

    expect(openSiteIds(invite(globalInviter())))->toBe([(int) $this->first->getKey()]);
});

it('gives an invitation with chosen sites only those sites', function (): void {
    $invitee = invite(globalInviter(), [(int) $this->second->getKey()]);

    expect(openSiteIds($invitee))->toBe([(int) $this->second->getKey()]);
});

it('changes nobody else, so earlier account-wide roles and super admins stay as they were', function (): void {
    $actor = globalInviter();
    $accountWide = plainAccount();
    $accountWide->assignGlobalRole(RolePreset::Editor->roleName());

    $before = everyRoleRow();

    $invitee = invite($actor);
    $othersAfter = array_values(array_filter(everyRoleRow(), fn (array $row): bool => $row['model_id'] !== (int) $invitee->getKey()));

    expect($othersAfter)->toBe($before)
        ->and(openSiteIds($accountWide))->toBe([])
        ->and(SiteAccess::forActor($actor)->isGlobal())->toBeTrue();
});

it('refuses an inviter who manages only some sites when the request names no site or one of the others', function (bool $teams, array $chosen): void {
    siteRolesPerTeam($teams);
    $inviter = administratorOf($this->first);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($teams ? $this->first->getKey() : null);
    $siteIds = array_values(array_map(fn (string $site): int => (int) $this->{$site}->getKey(), $chosen));

    expect(Gate::forUser($inviter)->allows('create', RealSiteScopedAdminResourceUser::class))->toBeTrue()
        ->and(fn (): RealSiteScopedAdminResourceUser => invite($inviter, $siteIds))->toThrow(AuthorizationException::class)
        ->and(invitedColleague())->toBeNull();
    Notification::assertNothingSent();
})->with([false, true])->with(['no sites' => [[]], 'a site they cannot open' => [['second']], 'their own site and another' => [['first', 'second']]]);

it('sends nothing when a site-limited person forges the invitation request', function (bool $namesEverySite): void {
    $siteIds = $namesEverySite ? [$this->first->getKey(), $this->second->getKey()] : [];
    $inviter = administratorOf($this->first);
    test()->actingAs($inviter);
    $before = everyRoleRow();

    $list = Livewire::test(ListUsers::class);

    try {
        $list->call('mountAction', 'inviteUser')
            ->set('mountedActions.0.data', [
                'name' => 'New Colleague',
                'email' => 'colleague@example.test',
                'preset' => RolePreset::Editor->value,
                'site_ids' => $siteIds,
            ])
            ->call('callMountedAction');
    } catch (Throwable) {
        // However the request is turned away, what matters is that nothing was written.
    }

    expect(invitedColleague())->toBeNull()
        ->and(everyRoleRow())->toBe($before);
    Notification::assertNothingSent();
})->with(['no sites' => [false], 'every site' => [true]]);

it('never turns a chosen site that has gone into every site when the role is changed', function (): void {
    test()->actingAs(globalInviter());

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->set('mountedActions.0.data.name', 'New Colleague')
        ->set('mountedActions.0.data.email', 'colleague@example.test')
        ->set('mountedActions.0.data.site_ids', [999999])
        ->set('mountedActions.0.data.preset', RolePreset::Administrator->value)
        ->callMountedAction()
        ->assertHasActionErrors(['site_ids.0']);

    expect(invitedColleague())->toBeNull();
    Notification::assertNothingSent();
});

it('checks the inviter again on each site, so one who loses their access while inviting creates no account', function (): void {
    $actor = globalInviter();

    // Take super admin away after the first check has passed, as another administrator could.
    RealSiteScopedAdminResourceUser::created(function () use ($actor): void {
        DB::table('model_has_roles')->where('model_id', $actor->getKey())->delete();
    });

    expect(fn (): RealSiteScopedAdminResourceUser => invite($actor))->toThrow(AuthorizationException::class)
        ->and(invitedColleague())->toBeNull();
    Notification::assertNothingSent();
});

it('lets only someone who works on every site change the account of a person invited to all sites', function (): void {
    foreach (['View:User', 'Update:User', 'Delete:User'] as $permission) {
        InviteUserAction::roleFor(RolePreset::Administrator)->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $inviter = globalInviter();
    $oneSite = administratorOf($this->first);
    $bothSites = administratorOf($this->first);
    GrantUserSiteAccessAction::run($inviter, $bothSites, [['site_id' => $this->second->getKey(), 'role_ids' => [(int) InviteUserAction::roleFor(RolePreset::Administrator)->getKey()]]]);
    $invitee = invite($inviter);
    InvitationPasswordBroker::revoke($invitee);

    foreach (['update', 'delete'] as $ability) {
        expect(Gate::forUser($oneSite->refresh())->allows($ability, $invitee))->toBeFalse()
            ->and(Gate::forUser($bothSites->refresh())->allows($ability, $invitee))->toBeTrue()
            ->and(Gate::forUser($inviter)->allows($ability, $invitee))->toBeTrue();
    }

    test()->actingAs($oneSite);
    Livewire::test(EditUser::class, ['record' => $invitee->getKey()])->assertForbidden();
});

it('names the role and what it allows when an invitation is sent again', function (bool $teams, bool $chosen): void {
    siteRolesPerTeam($teams);
    $inviter = globalInviter();
    $invitee = invite($inviter, $chosen ? [(int) $this->first->getKey()] : []);
    Notification::fake();

    ResendUserInvitationAction::run($invitee, $inviter);

    Notification::assertSentTo($invitee, UserInvitationNotification::class, function (UserInvitationNotification $notification) use ($invitee): bool {
        $lines = implode(' ', array_map(strval(...), $notification->toMail($invitee)->introLines));

        expect($lines)->toContain('Your role is Editor.')
            ->toContain(RolePreset::Editor->canDo()[0]);

        return true;
    });
})->with(['roles apply everywhere' => [false], 'roles apply per site' => [true]])->with(['all sites' => [false], 'one site' => [true]]);

it('names no single role when the person has a different one on each site', function (): void {
    $inviter = globalInviter();
    $invitee = invite($inviter, [(int) $this->first->getKey()]);
    GrantUserSiteAccessAction::run($inviter, $invitee, [['site_id' => $this->second->getKey(), 'role_ids' => [(int) InviteUserAction::roleFor(RolePreset::Author)->getKey()]]]);
    Notification::fake();

    ResendUserInvitationAction::run($invitee, $inviter);

    Notification::assertSentTo($invitee, UserInvitationNotification::class, fn (UserInvitationNotification $notification): bool => ! str_contains(implode(' ', array_map(strval(...), $notification->toMail($invitee)->introLines)), 'Your role is'));
});

it('sends an invitation to all sites without reading everyone who works on them', function (): void {
    $inviter = globalInviter();
    $count = function (string $email) use ($inviter): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        InviteUserAction::run(new UserInvitationData('New Colleague', $email, RolePreset::Editor, []), $inviter);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count('warm-up@example.test');
    $quiet = $count('quiet@example.test');

    $role = InviteUserAction::roleFor(RolePreset::Editor);
    for ($people = 0; $people < 10; $people++) {
        $member = plainAccount();
        foreach ([$this->first, $this->second] as $site) {
            DB::table('model_has_roles')->insert(['role_id' => $role->getKey(), 'model_type' => $member->getMorphClass(), 'model_id' => $member->getKey(), 'team_id' => $site->getKey()]);
        }
    }

    expect($count('busy@example.test'))->toBe($quiet);
});

it('keeps the role on the account when there is no site to give it on', function (): void {
    Site::query()->get()->each->delete();

    $invitee = invite(globalInviter());

    expect($invitee->hasGlobalRole(InviteUserAction::roleFor(RolePreset::Editor)))->toBeTrue()
        ->and(openSiteIds($invitee))->toBe([]);
});
