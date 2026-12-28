<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Tests\Fixtures\Users\HostMember;
use Capell\Admin\Tests\Fixtures\Users\ListHostMembers;
use Capell\Core\Database\Factories\RoleFactory;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;

use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('can list users', function (): void {
    /** @var class-string<User> $model */
    /** @var class-string $model */
    $model = config('auth.providers.users.model');

    $totalUsers = $model::query()->count();

    /** @var EloquentCollection<int, User> $users */
    $users = UserFactory::new()->count(5)->create();

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->assertCountTableRecords($totalUsers + 5)
        ->assertCanSeeTableRecords($users);
});

it('can search users', function (): void {
    /** @var class-string<User> $model */
    /** @var class-string $model */
    $model = config('auth.providers.users.model');

    $totalUsers = $model::query()->count();

    /** @var EloquentCollection<int, User> $users */
    $users = UserFactory::new()
        ->sequence(fn (Sequence $sequence): array => ['name' => sprintf('User(%d)', $sequence->index)])
        ->count(3)
        ->create();

    $name = $users->random()->name;

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->assertCountTableRecords($totalUsers + 3)
        ->searchTable($name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords($users->where('name', $name))
        ->assertCanNotSeeTableRecords($users->where('name', '!=', $name));
});

it('can sort users', function (): void {
    /** @var class-string<User> $model */
    /** @var class-string $model */
    $model = config('auth.providers.users.model');

    $totalUsers = $model::query()->count();

    /** @var EloquentCollection<int, User> $users */
    $users = UserFactory::new()->count(5)->create();
    $usersInDatabaseOrder = $model::query()
        ->whereKey($users->modelKeys())
        ->orderBy('name')
        ->get();

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->assertCountTableRecords($totalUsers + 5)
        ->sortTable('name')
        ->assertCanSeeTableRecords($usersInDatabaseOrder, inOrder: true);
});

it('can group delete users', function (): void {
    $user = UserFactory::new()->createOne();
    /** @var EloquentCollection<int, User> $users */
    $users = UserFactory::new()->count(5)->create();

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->selectTableRecords($users)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertHasNoFormErrors();

    assertModelExists($user);

    foreach ($users as $deletedUser) {
        assertModelMissing($deletedUser, ['id' => $deletedUser->id]);
    }
});

it('leaves a person as they were when something that follows from the deletion fails, and says so', function (): void {
    /** @var EloquentCollection<int, User> $users */
    $users = UserFactory::new()->count(2)->create();
    $kept = $users->firstOrFail();
    $deleted = $users->reverse()->firstOrFail();
    $kept->roles()->attach((new RoleFactory)->create(['name' => 'Member']));
    Event::listen('eloquent.deleted: ' . User::class, function (User $user) use ($kept): void {
        // What an extension does first is undone too.
        DB::table('users')->where('id', test()->authenticatedUser()->getKey())->update(['name' => 'Changed for ' . $user->getKey()]);
        throw_if($user->is($kept), RuntimeException::class, 'An extension could not close the account.');
    });

    Livewire::test(ListUsers::class)
        ->selectTableRecords($users)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_partial.title', 1, ['count' => '1', 'total' => '2']));

    assertModelExists($kept);
    assertModelMissing($deleted);
    expect($kept->roles()->count())->toBe(1)
        ->and(DB::table('users')->where('name', 'Changed for ' . $kept->getKey())->exists())->toBeFalse()
        ->and(DB::table('users')->where('name', 'Changed for ' . $deleted->getKey())->exists())->toBeTrue();
});

it('says that nobody was deleted when the only deletion fails', function (): void {
    $person = UserFactory::new()->createOne();
    Event::listen('eloquent.deleted: ' . User::class, fn (): never => throw new RuntimeException('An extension could not close the account.'));

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$person->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(
            Notification::make()
                ->danger()
                ->title(trans_choice('filament-actions::delete.multiple.notifications.deleted_none.title', 1, ['count' => '1', 'total' => '1']))
                ->body('<p>' . trans_choice('capell-admin::users_list.deletion_undone', 1, ['count' => 1]) . '</p>')
                ->persistent(),
        );

    assertModelExists($person);
});

it('gives a person their roles back when a listener refuses the deletion without an error', function (): void {
    $person = UserFactory::new()->createOne();
    $person->roles()->attach((new RoleFactory)->create(['name' => 'Member']));
    Event::listen('eloquent.deleting: ' . User::class, function (User $user): bool {
        // The permission package takes the roles away before a later listener is asked.
        $user->roles()->detach();

        return false;
    });

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$person->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_none.title', 1, ['count' => '1', 'total' => '1']));

    assertModelExists($person);
    expect($person->roles()->count())->toBe(1);
});

it('says that a person was deleted when only work after the commit fails', function (): void {
    $person = UserFactory::new()->createOne();
    Event::listen('eloquent.deleted: ' . User::class, function (): void {
        // An extension starts its job in a transaction of its own, for after the commit.
        DB::transaction(fn () => DB::afterCommit(fn (): never => throw new RuntimeException('The queue is down.')));
    });

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$person->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted.title'));

    assertModelMissing($person);
});

it('can filter users by role', function (): void {
    $adminRole = (new RoleFactory)->create(['name' => 'Admin']);
    $editorRole = (new RoleFactory)->create(['name' => 'Editor']);

    $adminUser = UserFactory::new()->createOne();
    $adminUser->roles()->attach($adminRole);

    $editorUser = UserFactory::new()->createOne();
    $editorUser->roles()->attach($editorRole);

    $otherUser = UserFactory::new()->createOne();

    Livewire::test(ListUsers::class)
        ->filterTable('roles', $adminRole->id)
        ->assertCanSeeTableRecords([$adminUser])
        ->assertCanNotSeeTableRecords([$editorUser, $otherUser]);

    Livewire::test(ListUsers::class)
        ->filterTable('roles', $editorRole->id)
        ->assertCanSeeTableRecords([$editorUser])
        ->assertCanNotSeeTableRecords([$adminUser, $otherUser]);
});

it('can select any editable role to edit from a user row', function (): void {
    $firstRole = (new RoleFactory)->create(['name' => 'First role']);
    $secondRole = (new RoleFactory)->create(['name' => 'Second role']);
    $user = UserFactory::new()->createOne();
    $user->roles()->attach([$firstRole->id, $secondRole->id]);

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->mountTableAction('edit-role', $user)
        ->assertSchemaStateSet([
            'role_id' => null,
        ])
        ->setTableActionData([
            'role_id' => $secondRole->id,
        ])
        ->callMountedTableAction()
        ->assertRedirect(RoleResource::getUrl('edit', ['record' => $secondRole]));
});

it('can filter users by verified status', function (): void {
    $verifiedUser = UserFactory::new()->createOne(['email_verified_at' => now()]);
    $unverifiedUser = UserFactory::new()->createOne(['email_verified_at' => null]);

    Livewire::test(ListUsers::class)
        ->filterTable('email_verified_at', true)
        ->assertCanSeeTableRecords([$verifiedUser])
        ->assertCanNotSeeTableRecords([$unverifiedUser]);

    Livewire::test(ListUsers::class)
        ->filterTable('email_verified_at', false)
        ->assertCanSeeTableRecords([$unverifiedUser])
        ->assertCanNotSeeTableRecords([$verifiedUser]);
});

it('lists, searches and sorts users when the host users table has no email_verified_at column', function (): void {
    $hidden = UserFactory::new()->createOne(['name' => 'Brackenridge']);
    $found = UserFactory::new()->createOne(['name' => 'Quillfeather']);
    Schema::table('users', fn ($table) => $table->dropColumn('email_verified_at'));

    // SQLite reads an unknown double-quoted identifier as a string, so a query naming the dropped
    // column would pass here and fail on MySQL. Assert on the SQL instead.
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        Livewire::test(ListUsers::class)
            ->assertSuccessful()
            ->assertTableColumnDoesNotExist('email_verified_at')
            // Searching covers only visible columns, so show every toggleable column first.
            ->toggleAllTableColumns()
            ->searchTable('Quillfeather')
            ->assertCanSeeTableRecords([$found])
            ->assertCanNotSeeTableRecords([$hidden])
            ->searchTable('')
            ->sortTable('name', 'desc')
            ->assertSuccessful();

        expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'email_verified_at'))->all())->toBe([]);
    } finally {
        Schema::table('users', fn ($table) => $table->timestamp('email_verified_at')->nullable());
    }
});

it('reads the email_verified_at column from a host replacement users resource model', function (): void {
    // The host's replacement resource lists its own members table, which has no email_verified_at,
    // while Capell's default users table still has it.
    Schema::create('host_members', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password')->nullable();
        // The users list searches bio too; only email_verified_at is missing from this host table.
        $table->text('bio')->nullable();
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

        $page = Livewire::test(ListHostMembers::class)
            ->assertSuccessful()
            ->assertTableColumnDoesNotExist('email_verified_at')
            ->toggleAllTableColumns()
            ->searchTable('Wrenfield')
            ->assertCanSeeTableRecords([$member]);

        expect(array_keys($page->instance()->getTable()->getFilters()))->not->toContain('email_verified_at')
            ->and(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'email_verified_at'))->all())->toBe([]);
    } finally {
        Relation::morphMap($morphMap, merge: false);
        Schema::drop('host_members');
    }
});

it('lists and searches a host replacement users resource whose table has no bio column', function (): void {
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
        $hidden = HostMember::query()->create(['name' => 'Brackenridge', 'email' => 'brackenridge@example.test']);

        Livewire::test(ListHostMembers::class)
            ->assertSuccessful()
            ->assertTableColumnDoesNotExist('bio')
            // Searching covers only visible columns, so show every toggleable column first.
            ->toggleAllTableColumns()
            ->searchTable('Wrenfield')
            ->assertCanSeeTableRecords([$member])
            ->assertCanNotSeeTableRecords([$hidden]);

        // SQLite reads an unknown double-quoted identifier as a string, so assert on the SQL.
        expect(collect($queries)->filter(fn (string $sql): bool => preg_match('/\bbio\b/', $sql) === 1)->all())->toBe([]);
    } finally {
        Relation::morphMap($morphMap, merge: false);
        Schema::drop('host_members');
    }
});

it('distinguishes user assignments from shared role permission editing', function (): void {
    $role = (new RoleFactory)->create(['name' => 'Shared editor']);
    $user = UserFactory::new()->createOne();
    $user->roles()->attach($role);

    Livewire::test(ListUsers::class)
        ->assertTableActionExists('edit', fn ($action): bool => $action->getLabel() === __('capell-admin::button.edit_user'))
        ->assertTableActionExists('edit-role', fn ($action): bool => $action->getLabel() === __('capell-admin::button.edit_role_permissions'))
        ->assertTableActionExists('edit-role', fn ($action): bool => $action->getModalDescription() === __('capell-admin::generic.shared_role_permissions_notice'))
        ->mountTableAction('edit-role', $user)
        ->assertFormFieldExists('role_id', function (Select $field) use ($role): bool {
            $option = $field->getOptions()[$role->id] ?? '';

            return is_string($option) && str_contains($option, $role->name) && str_contains($option, (string) __('capell-admin::generic.role_scope_global'));
        });
});

it('batches role scope queries when rendering users sharing a role', function (): void {
    $role = (new RoleFactory)->create(['name' => 'Shared visible role']);
    $users = UserFactory::new()->createMany(25);
    foreach ($users as $user) {
        $user->roles()->attach($role);
    }

    $page = Livewire::test(ListUsers::class)->assertSuccessful();
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $page->set('tableRecordsPerPage', 50)->assertSuccessful()->assertCanSeeTableRecords($users);
        $queries = collect(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    $scopeQueries = $queries->filter(fn (array $query): bool => preg_match('/^select ["`]?id["`]? from ["`]?roles["`]?/', $query['query']) === 1 && ! str_contains($query['query'], 'limit 1'));
    expect(count($scopeQueries))->toBeLessThanOrEqual(1);
    foreach ($page->instance()->getTableRecords() as $record) {
        if ($users->contains('id', $record->getKey())) {
            $page->assertTableActionVisible('edit-role', $record);
        }
    }
});

it('rechecks role scope and policy at submission after row visibility was cached', function (string $restriction): void {
    test()->actingAsUser();
    $policy = new class
    {
        public bool $blocked = false;
    };
    Gate::before(fn (User $actor, string $ability, array $arguments): bool => ! ($policy->blocked && $ability === 'update' && ($arguments[0] ?? null) instanceof Role));
    $role = (new RoleFactory)->create(['name' => 'Previously editable role']);
    $user = test()->authenticatedUser();
    $user->roles()->attach($role);
    $page = Livewire::test(ListUsers::class)->assertSuccessful();
    $record = $page->instance()->getTableRecords()->firstWhere('id', $user->id);
    expect($record)->toBeInstanceOf(User::class);
    $action = $page->instance()->getTable()->getAction('edit-role')->record($record);
    expect($action->isVisible())->toBeTrue();

    $originalScopes = Role::getAllGlobalScopes();
    try {
        if ($restriction === 'scope') {
            Role::addGlobalScope('submission-role-scope', fn (Builder $query) => $query->whereKeyNot($role->id));
        } else {
            $policy->blocked = true;
        }

        try {
            $action->call(['data' => ['role_id' => $role->id]]);
            $this->fail('A role that is no longer editable must not be submitted.');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(403);
        }
    } finally {
        Role::setAllGlobalScopes($originalScopes);
    }
})->with(['scope', 'policy']);

it('names roles in plain words in the role filter and column, never by their stored key', function (): void {
    // Nobody holds this role, so only the filter can be showing its name.
    Role::findOrCreate('page_reviewer', 'web');
    Role::findOrCreate('page_contributor', 'web');
    /** @var User $user */
    $user = UserFactory::new()->create();
    $user->assignRole('page_contributor');

    Livewire::test(ListUsers::class)
        ->assertSee(__('capell-admin::roles.page_reviewer.label'))
        ->assertDontSee('page_reviewer')
        ->assertSee(__('capell-admin::roles.page_contributor.label'))
        ->assertDontSee('page_contributor');
});
