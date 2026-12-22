<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Users\SendTwoFactorRemindersAction;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Notifications\TwoFactorReminderNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

function addTwoFactorColumn(): void
{
    if (! Schema::hasColumn('users', 'app_authentication_secret')) {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('app_authentication_secret')->nullable();
        });
    }
}

/** Filament's emailed-code two-factor stores a true/false flag per person. */
function addEmailCodeColumn(): void
{
    if (! Schema::hasColumn('users', 'has_email_authentication')) {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('has_email_authentication')->default(false);
        });
    }
}

function inviteUser(Model $user): void
{
    DB::table(InvitationPasswordBroker::table())->insert([
        'email' => $user->getAttribute('email'),
        'token' => 'hashed-token-' . $user->getKey(),
        'created_at' => now(),
    ]);
}

/** @param list<string> $permissions */
function siteScopedUser(Site $site, array $permissions = []): RealSiteScopedAdminResourceUser
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    $role = Role::query()->create(['name' => fake()->unique()->uuid(), 'guard_name' => 'web']);

    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $user = new RealSiteScopedAdminResourceUser;
    $user->forceFill(['name' => 'Site user', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
    $user->assignRoleForSite($site, $role);

    return $user->refresh();
}

/** The account-wide panel user role, which opens the admin on every site. */
function grantAdminAccess(Model $user): void
{
    $registrar = resolve(PermissionRegistrar::class);
    $team = $registrar->getPermissionsTeamId();
    $registrar->setPermissionsTeamId(null);
    $role = Role::findOrCreate(Utils::getPanelUserRoleName(), 'web');
    $registrar->setPermissionsTeamId($team);

    DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => null,
    ]);
}

/** @return array<string, string> tile label => value */
function userTiles(): array
{
    Cache::flush();

    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => UserResource::class])->html();
    preg_match_all(
        '/fi-wi-stats-overview-stat-label"[^>]*>\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value"[^>]*>\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );

    $tiles = [];

    foreach ($matches as $match) {
        $tiles[html_entity_decode($match[1])] = html_entity_decode($match[2]);
    }

    return $tiles;
}

beforeEach(function (): void {
    test()->actingAsAdmin();
});

afterEach(function (): void {
    // A schema change commits the open transaction on MariaDB, so put the table back by hand.
    if (Schema::hasColumn('users', 'app_authentication_secret')) {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('app_authentication_secret'));
    }
});

it('counts super admins, editors, pending invites and people without two-factor', function (): void {
    addTwoFactorColumn();
    // The signed-in admin from beforeEach has no secret.
    test()->createUserWithRole('super_admin', ['app_authentication_secret' => 'secret']);
    Role::findOrCreate((string) config('capell.roles.editor', 'editor'), 'web');
    test()->createUserWithRole('editor');
    test()->createUserWithRole('editor', ['app_authentication_secret' => 'secret']);
    test()->createUserWithRole('editor', ['app_authentication_secret' => 'secret']);
    inviteUser(test()->createUser(['app_authentication_secret' => 'secret']));

    $withoutTwoFactor = User::query()->whereNull('app_authentication_secret')->count();

    expect(userTiles())->toMatchArray([
        'Super admins' => '2',
        'Editors' => '3',
        'Pending invites' => '1',
        'Two-factor off' => (string) $withoutTwoFactor,
    ]);
});

it('leaves out the two-factor tile, column and filter when the users table stores no two-factor secret', function (): void {
    expect(Schema::hasColumn('users', 'app_authentication_secret'))->toBeFalse()
        ->and(userTiles())->toHaveKeys(['Super admins', 'Editors', 'Pending invites', 'No admin access'])
        ->not->toHaveKey('Two-factor off');

    $list = Livewire::test(ListUsers::class)
        ->assertTableColumnDoesNotExist('two_factor')
        ->assertTableBulkActionDoesNotExist('remind-two-factor')
        ->instance();
    assert($list instanceof ListUsers);

    expect($list->getTable()->getFilter('two_factor'))->toBeNull()
        ->and($list->getTable()->getFilter('status'))->not->toBeNull();
});

it('shows only the people each tile counts when its filter is applied', function (): void {
    addTwoFactorColumn();
    $invited = test()->createUser();
    inviteUser($invited);
    $secured = test()->createUserWithRole('super_admin', ['app_authentication_secret' => 'secret']);
    $unsecured = test()->createUserWithRole('super_admin');
    $noAccess = test()->createUser();

    Livewire::test(ListUsers::class)
        ->assertSeeLivewire(ListKitStatsWidget::class)
        ->filterTable('status', 'invited')
        ->assertCanSeeTableRecords([$invited])
        ->assertCanNotSeeTableRecords([$secured, $unsecured, $noAccess])
        ->removeTableFilters()
        ->filterTable('status', 'no_admin_access')
        ->assertCanSeeTableRecords([$noAccess])
        ->assertCanNotSeeTableRecords([$invited, $secured, $unsecured])
        ->removeTableFilters()
        ->filterTable('two_factor', false)
        ->assertCanSeeTableRecords([$unsecured, $invited])
        ->assertCanNotSeeTableRecords([$secured]);
});

it('counts only the people a site manager may see', function (): void {
    addTwoFactorColumn();
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;

    try {
        $site = Site::factory()->createOne();
        $foreignSite = Site::factory()->createOne();
        $viewer = siteScopedUser($site, ['ViewAny:User']);
        $local = siteScopedUser($site);
        $foreign = siteScopedUser($foreignSite);
        grantAdminAccess($local);
        grantAdminAccess($foreign);
        $invitedLocal = siteScopedUser($site);
        $invitedForeign = siteScopedUser($foreignSite);
        inviteUser($invitedLocal);
        inviteUser($invitedForeign);
        $registrar->setPermissionsTeamId($site->getKey());

        test()->actingAs($viewer);

        // The viewer, the local user and the local invitee; nobody from the other site.
        expect(userTiles())->toMatchArray(['Pending invites' => '1', 'Two-factor off' => '3']);

        Livewire::test(ListUsers::class)
            ->filterTable('status', 'active')
            ->assertCanSeeTableRecords([$local])
            ->assertCanNotSeeTableRecords([$foreign, $viewer]);
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
    }
});

it('records the last sign-in without touching the account', function (): void {
    $user = test()->createUser();
    $updatedAt = $user->updated_at?->toDateTimeString();

    $this->travel(5)->minutes();
    event(new Login('web', $user, false));

    $user->refresh();

    expect($user->getAttribute('last_signed_in_at'))->not->toBeNull()
        ->and($user->updated_at?->toDateTimeString())->toBe($updatedAt);
});

it('counts people with no sign-in for 90 days as inactive and filters the list to them', function (): void {
    $dormant = test()->createUser(['last_signed_in_at' => now()->subDays(91)]);
    $recent = test()->createUser(['last_signed_in_at' => now()->subDays(89)]);
    $neverRecorded = test()->createUser(['last_signed_in_at' => null]);

    expect(userTiles())->toMatchArray(['Inactive' => '1']);

    Livewire::test(ListUsers::class)
        ->filterTable('inactive')
        ->assertCanSeeTableRecords([$dormant])
        ->assertCanNotSeeTableRecords([$recent, $neverRecorded]);
});

it('emails a two-factor reminder only to selected people who sign in without it, at most once a day', function (): void {
    addTwoFactorColumn();
    addEmailCodeColumn();
    Notification::fake();
    $unsecured = test()->createUser();
    $secured = test()->createUser(['app_authentication_secret' => 'secret']);
    $emailCodes = test()->createUser(['has_email_authentication' => true]);
    $invited = test()->createUser();
    inviteUser($invited);

    Livewire::test(ListUsers::class)
        ->callTableBulkAction('remind-two-factor', [$unsecured, $secured, $emailCodes, $invited])
        ->assertNotified('Reminder sent to 1 person');

    Notification::assertSentTo($unsecured, TwoFactorReminderNotification::class, function (TwoFactorReminderNotification $reminder) use ($unsecured): bool {
        $mail = $reminder->toMail($unsecured);

        return $mail->subject === 'Turn on two-factor sign-in for ' . parse_url((string) $mail->actionUrl, PHP_URL_HOST)
            && str_starts_with((string) $mail->actionUrl, 'http');
    });
    Notification::assertNotSentTo([$secured, $emailCodes, $invited], TwoFactorReminderNotification::class);

    Livewire::test(ListUsers::class)
        ->callTableBulkAction('remind-two-factor', [$unsecured])
        ->assertNotified('No reminders sent');

    Notification::assertSentTimes(TwoFactorReminderNotification::class, 1);
});

it('sends a two-factor reminder from the list only to people the viewer may edit', function (array $permissions, bool $sent): void {
    $permissions = array_values(array_filter($permissions, is_string(...)));
    addTwoFactorColumn();
    Notification::fake();
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;

    try {
        $site = Site::factory()->createOne();
        $viewer = siteScopedUser($site, $permissions);
        $target = siteScopedUser($site);
        $registrar->setPermissionsTeamId($site->getKey());
        test()->actingAs($viewer);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$target])
            ->callTableBulkAction('remind-two-factor', [$target]);

        expect(Notification::sent($target, TwoFactorReminderNotification::class))->toHaveCount($sent ? 1 : 0);
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
    }
})->with([
    'may only view people' => [['ViewAny:User'], false],
    'may edit people' => [['ViewAny:User', 'Update:User'], true],
]);

it('keeps names in the reminder as plain text, never Markdown links or emphasis', function (): void {
    addTwoFactorColumn();
    Notification::fake();
    $target = test()->createUser();
    $actor = test()->createUserWithRole('super_admin', ['name' => '[Verify your account](https://evil.test) *now*']);

    expect(SendTwoFactorRemindersAction::run([$target], $actor))->toBe(1);

    Notification::assertSentTo($target, TwoFactorReminderNotification::class, function (TwoFactorReminderNotification $reminder) use ($target): bool {
        $html = (string) $reminder->toMail($target)->render();

        expect($html)->not->toContain('https://evil.test"')
            ->and($html)->not->toContain('<em>now</em>')
            ->and($html)->toContain('[Verify your account](https://evil.test) *now* asked you');

        return true;
    });
});

it('writes the reminder in the admin language the person chose', function (): void {
    addTwoFactorColumn();
    Notification::fake();
    $language = Language::factory()->forCountry('Deutsch', 'de', 'de', 'de')->create(['status' => true]);
    $target = test()->createUser(['preferred_admin_language_id' => $language->getKey()]);

    SendTwoFactorRemindersAction::run([$target], auth()->user());

    Notification::assertSentTo($target, TwoFactorReminderNotification::class, fn (TwoFactorReminderNotification $reminder): bool => $reminder->locale === 'de');
});

it('counts emailed-code two-factor as on in the column, the filter and the tile', function (): void {
    addEmailCodeColumn();
    $emailCodes = test()->createUser(['has_email_authentication' => true]);
    $without = test()->createUser(['has_email_authentication' => false]);
    $withoutCount = User::query()->where('has_email_authentication', false)->count();

    expect(userTiles())->toMatchArray(['Two-factor off' => (string) $withoutCount]);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('two_factor', true, $emailCodes)
        ->assertTableColumnStateSet('two_factor', false, $without)
        ->filterTable('two_factor', false)
        ->assertCanSeeTableRecords([$without])
        ->assertCanNotSeeTableRecords([$emailCodes])
        ->removeTableFilters()
        ->filterTable('two_factor', true)
        ->assertCanSeeTableRecords([$emailCodes])
        ->assertCanNotSeeTableRecords([$without]);
});
