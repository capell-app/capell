<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Fixtures\Users\EditHostMember;
use Capell\Admin\Tests\Fixtures\Users\HostMember;
use Capell\Admin\Tests\Support\SiteScopedUserFactory;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Models\UserWithoutMedia;
use Capell\Tests\Fixtures\Policies\UserPolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('can retrieve data', function (): void {
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, [
        'record' => $user->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.user_identity'))
        ->assertSee(__('capell-admin::generic.user_identity_description'))
        ->assertSee(__('capell-admin::form.user_credentials'))
        ->assertSee(__('capell-admin::generic.user_credentials_description'))
        ->assertSee(__('capell-admin::generic.user_password_confirmation_info'))
        ->assertSee(__('capell-admin::generic.user_profile_description'))
        ->assertSchemaStateSet([
            'name' => $user->name,
        ]);
});

it('can retrieve data for host user models without media support', function (): void {
    config()->set('auth.providers.users.model', UserWithoutMedia::class);
    Relation::morphMap(['user_without_media' => UserWithoutMedia::class]);
    Gate::policy(UserWithoutMedia::class, UserPolicy::class);

    $user = UserWithoutMedia::query()->create([
        'name' => 'Plain Host User',
        'email' => 'plain-host-user@example.test',
        'password' => 'password',
    ]);

    Livewire::test(EditUser::class, [
        'record' => $user->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertSchemaStateSet([
            'name' => 'Plain Host User',
        ]);
});

it('edits a user', function (): void {
    $user = UserFactory::new()->createOne(['name' => 'Old Name']);

    $payload = [
        'name' => 'Updated Name',
        'email' => $user->email,
        'roles' => [],
    ];

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm($payload)
        ->call('save')
        ->assertHasNoFormErrors();

    assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'Updated Name',
    ]);
});

it('edits a user preferred admin language', function (): void {
    $language = Language::factory()->english()->create(['status' => true]);
    Language::factory()->forCountry('Deutsch', 'de_DE', 'de', 'de', order: 2)->create(['status' => true]);
    $user = UserFactory::new()->createOne(['name' => 'Locale User']);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => 'Locale User',
            'email' => $user->email,
            'preferred_admin_language_id' => $language->getKey(),
            'roles' => [],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    assertDatabaseHas('users', [
        'id' => $user->id,
        'preferred_admin_language_id' => $language->getKey(),
    ]);
});

it('shows the admin language field only when there are two admin languages to choose from', function (): void {
    config()->set('app.locale', 'en');
    Language::factory()->english()->create(['status' => true]);
    // Enabled for the site, but the admin has no Welsh translations, so English is the only admin language.
    $welsh = Language::factory()->forCountry('Cymraeg', 'cy_GB', 'cy', 'gb-wls', order: 2)->create(['status' => true]);
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->assertFormFieldHidden('preferred_admin_language_id');

    $welsh->delete();
    Language::factory()->forCountry('Deutsch', 'de_DE', 'de', 'de', order: 3)->create(['status' => true]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->assertFormFieldVisible('preferred_admin_language_id');
});

it('persists notification preference overrides from the user edit form', function (): void {
    $user = UserFactory::new()->createOne(['name' => 'Operations User']);
    // It does not say who may have it, so whoever may edit the account decides.
    resolve(AdminNotificationGroupRegistry::class)->register('open_group', 'Open group', 'Anyone may have it.', static fn (): Collection => new Collection);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => 'Operations User',
            'email' => $user->email,
            'roles' => [],
            'admin_notification_subscriptions' => ['open_group'],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $subscription = AdminNotificationSubscription::query()
        ->where('user_type', $user::class)
        ->where('user_id', $user->getKey())
        ->where('group_key', 'open_group')
        ->firstOrFail();

    expect($subscription->subscribed)->toBeTrue();
});

it('validates preferred admin language before saving the user form', function (): void {
    $disabledLanguage = Language::factory()->english()->create(['status' => false]);
    Language::factory()->forCountry('Deutsch', 'de_DE', 'de', 'de', order: 2)->create(['status' => true]);
    $user = UserFactory::new()->createOne(['name' => 'Original Name']);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => 'Changed Name',
            'email' => $user->email,
            'preferred_admin_language_id' => $disabledLanguage->getKey(),
            'roles' => [],
        ])
        ->call('save')
        ->assertHasFormErrors(['preferred_admin_language_id']);

    assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'Original Name',
        'preferred_admin_language_id' => null,
    ]);
});

it('shows validation errors for missing required fields on edit', function (): void {
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => '',
            'email' => '',
        ])
        ->call('save')
        ->assertHasFormErrors(['name', 'email']);
});

it('shows validation error for invalid email on edit', function (): void {
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm([
            'name' => 'Valid Name',
            'email' => 'not-an-email',
        ])
        ->call('save')
        ->assertHasFormErrors(['email']);
});

it('does not let non super admins assign roles through the user form', function (): void {
    Gate::policy(User::class, UserPolicy::class);

    foreach (['view_user', 'view_any_user', 'update_user'] as $permissionName) {
        Permission::findOrCreate($permissionName);
    }

    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user', 'update_user']);

    $superAdminRole = Role::findOrCreate('super_admin');
    $targetUser = SiteScopedUserFactory::create($site);

    test()->actingAs($actor);

    Livewire::test(EditUser::class, ['record' => $targetUser->getKey()])
        ->fillForm([
            'name' => 'Updated Target User',
            'email' => $targetUser->email,
            'roles' => [$superAdminRole->getKey()],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(expectPresent($targetUser->fresh())->hasRole('super_admin'))->toBeFalse()
        ->and($targetUser->fresh()?->name)->toBe('Updated Target User');
});

it('does not resolve a foreign site user for editing despite host policy update permission', function (): void {
    Gate::policy(User::class, UserPolicy::class);
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user', 'update_user']);
    $foreign = SiteScopedUserFactory::create(Site::factory()->createOne());
    test()->actingAs($actor);

    expect(Gate::allows('update', $foreign))->toBeTrue();

    Livewire::test(EditUser::class, ['record' => $foreign->getKey()])->assertNotFound();
});

it('saves a host replacement users resource member whose table has no bio column', function (): void {
    Schema::create('host_members', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });
    $morphMap = Relation::morphMap();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        Relation::morphMap(['host_member' => HostMember::class]);
        $member = HostMember::query()->create(['name' => 'Wrenfield', 'email' => 'wrenfield@example.test']);

        Livewire::test(EditHostMember::class, ['record' => $member->getRouteKey()])
            ->assertSuccessful()
            ->assertFormFieldDoesNotExist('bio')
            ->assertFormFieldDoesNotExist('preferred_admin_language_id')
            ->fillForm(['name' => 'Wrenfield Ashby'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($member->refresh()->name)->toBe('Wrenfield Ashby')
            // SQLite reads an unknown double-quoted identifier as a string, so assert on the SQL.
            ->and(collect($queries)->filter(fn (string $sql): bool => preg_match('/\bbio\b/', $sql) === 1)->all())->toBe([]);
    } finally {
        Relation::morphMap($morphMap, merge: false);
        Schema::drop('host_members');
    }
});
