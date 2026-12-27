<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Permissions\AccessReadMemo;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\TraitUserAccess;
use Capell\Core\Tests\Support\Models\HasSitePermissionsTestUser;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function makeSitePermissionUserForTest(): HasSitePermissionsTestUser
{
    $user = new HasSitePermissionsTestUser;

    $user->forceFill([
        'name' => 'Site Scoped User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);
    $user->save();

    return $user;
}

it('does not treat roles scoped to the active site as global roles for another site', function (): void {
    $activeSite = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $role = Role::query()->create(['name' => 'site-editor', 'guard_name' => 'web']);
    $user = makeSitePermissionUserForTest();

    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $activeSite->getKey(),
    ]);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($activeSite->getKey());

    expect($user->hasRoleForSite($otherSite, $role))->toBeFalse();
});

it('treats null-team roles as global roles for every site', function (): void {
    $site = Site::factory()->createOne();
    $role = Role::query()->create(['name' => 'global-editor', 'guard_name' => 'web']);
    $user = makeSitePermissionUserForTest();

    $user->assignRole($role);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());

    expect($user->hasRoleForSite($site, $role))->toBeTrue();
});

it('queries the same users that satisfy the global admin predicate', function (): void {
    config()->set('capell.roles.super_admin', 'platform-admin');

    $site = Site::factory()->createOne();
    $role = Role::query()->create(['name' => 'platform-admin', 'guard_name' => 'web']);
    $nonWebRole = Role::query()->create(['name' => 'platform-admin', 'guard_name' => 'api']);
    $globalAdmin = makeSitePermissionUserForTest();
    $siteAdmin = makeSitePermissionUserForTest();
    $nonWebAdmin = makeSitePermissionUserForTest();
    makeSitePermissionUserForTest();

    $globalAdmin->assignRole($role);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $siteAdmin->getMorphClass(),
        'model_id' => $siteAdmin->getKey(),
        'team_id' => $site->getKey(),
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => $nonWebRole->getKey(),
        'model_type' => $nonWebAdmin->getMorphClass(),
        'model_id' => $nonWebAdmin->getKey(),
        'team_id' => null,
    ]);

    expect(HasSitePermissionsTestUser::query()->globalAdmins()->pluck('id')->all())
        ->toBe([$globalAdmin->getKey()])
        ->and($globalAdmin->isGlobalAdmin())->toBeTrue()
        ->and($siteAdmin->isGlobalAdmin())->toBeFalse()
        ->and($nonWebAdmin->isGlobalAdmin())->toBeFalse();
});

it('assigns removes and lists roles within a temporary site permission scope', function (): void {
    $site = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $role = Role::query()->create(['name' => 'site-reviewer', 'guard_name' => 'web']);
    $scopeRestoreRole = Role::query()->create(['name' => 'scope-restore-check', 'guard_name' => 'web']);
    $user = makeSitePermissionUserForTest();
    $registrar = resolve(PermissionRegistrar::class);

    $registrar->setPermissionsTeamId($otherSite->getKey());

    $user->assignRoleForSite($site, $scopeRestoreRole);
    $user->removeRoleForSite($site, $scopeRestoreRole);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $site->getKey(),
    ]);

    expect($registrar->getPermissionsTeamId())->toBe($otherSite->getKey())
        ->and($user->getRolesForSite($site)->pluck('name')->all())->toBe(['site-reviewer'])
        ->and((new TraitUserAccess)->rolesOnSite($user, $site)->pluck('name')->all())->toBe(['site-reviewer'])
        ->and((new TraitUserAccess)->rolesOnSite($user, $otherSite))->toHaveCount(0)
        ->and((new TraitUserAccess)->rolesOnSite(null, $site))->toHaveCount(0)
        ->and($user->hasRoleForSite($site, 'site-reviewer'))->toBeTrue()
        ->and($user->getAssignedSiteIds()->all())->toBe([$site->getKey()])
        ->and($user->isGlobalAdmin())->toBeFalse();

    DB::table('model_has_roles')
        ->where('role_id', $role->getKey())
        ->where('model_type', $user->getMorphClass())
        ->where('model_id', $user->getKey())
        ->where('team_id', $site->getKey())
        ->delete();

    expect($registrar->getPermissionsTeamId())->toBe($otherSite->getKey())
        ->and($user->getRolesForSite($site))->toHaveCount(0)
        ->and($user->hasRoleForSite($site, 'site-reviewer'))->toBeFalse()
        ->and($user->getAssignedSiteIds())->toHaveCount(0);
});

it('checks permissions against the requested site and restores the previous team id', function (): void {
    $site = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $role = Role::query()->create(['name' => 'site-publisher', 'guard_name' => 'web']);
    $permission = Permission::query()->create(['name' => 'publish pages', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $user = makeSitePermissionUserForTest();
    $registrar = resolve(PermissionRegistrar::class);

    $user->assignRoleForSite($site, $role);
    DB::table('model_has_roles')->insertOrIgnore([
        'role_id' => $role->getKey(),
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->getKey(),
        'team_id' => $site->getKey(),
    ]);
    $registrar->setPermissionsTeamId($otherSite->getKey());

    expect($user->hasPermissionForSite($site, 'publish pages'))->toBeTrue()
        ->and($registrar->getPermissionsTeamId())->toBe($otherSite->getKey());
});

it('answers a site permission only for the sites a person works on', function (): void {
    [$site, $otherSite] = Site::factory()->count(2)->create()->all();
    $role = Role::query()->create(['name' => 'site-publisher', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::query()->create(['name' => 'publish pages', 'guard_name' => 'web']));

    [$siteUser, $accountUser, $superAdmin] = [makeSitePermissionUserForTest(), makeSitePermissionUserForTest(), makeSitePermissionUserForTest()];
    foreach ([[$siteUser, $site->getKey()], [$accountUser, null], [$superAdmin, $site->getKey()]] as [$user, $siteId]) {
        DB::table('model_has_roles')->insert([
            'role_id' => $role->getKey(),
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->getKey(),
            'team_id' => $siteId,
        ]);
    }

    $superAdmin->assignGlobalRole('super_admin');

    expect($siteUser->hasPermissionForSite($site, 'publish pages'))->toBeTrue()
        ->and($siteUser->hasPermissionForSite($otherSite, 'publish pages'))->toBeFalse()
        ->and($accountUser->hasPermissionForSite($otherSite, 'publish pages'))->toBeTrue()
        ->and($superAdmin->hasPermissionForSite($otherSite, 'publish pages'))->toBeTrue();
});

it('reuses the global admin lookup during rendering but observes a revocation immediately', function (): void {
    config()->set('capell.roles.super_admin', 'render-admin');
    $admin = makeSitePermissionUserForTest();
    $admin->assignGlobalRole('render-admin');

    $other = makeSitePermissionUserForTest();
    $connection = DB::connection();
    $connection->forgetRecordModificationState();

    Route::get('/test-global-admin-lookups', function () use ($admin, $other, $connection): array {
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        $initial = [$admin->isGlobalAdmin(), $admin->isGlobalAdmin(), $other->isGlobalAdmin(), $other->isGlobalAdmin()];
        $queries = count($connection->getQueryLog());
        $admin->removeRole('render-admin');

        return [$initial, $queries, $admin->isGlobalAdmin()];
    });

    $this->getJson('/test-global-admin-lookups')
        ->assertOk()
        ->assertExactJson([[true, true, false, false], 2, false]);
});

it('observes a global role revoked through a separate writer connection in the same request', function (bool $preserveStickiness): void {
    config()->set('capell.roles.super_admin', 'render-admin');
    $admin = makeSitePermissionUserForTest();
    $admin->assignGlobalRole('render-admin');

    $connection = DB::connection();
    $connection->forgetRecordModificationState();

    $writerName = DB::getDefaultConnection() . '::write';
    $writer = DB::connection($writerName);
    // Keep the connection objects separate while sharing the SQLite test database and transaction.
    $writer->setPdo($connection->getPdo());

    Route::get('/test-admin-writer-revocation', function () use ($admin, $writer, $preserveStickiness): array {
        $before = $admin->isGlobalAdmin();
        $revoke = fn (): int => $writer->table('model_has_roles')
            ->where('model_type', $admin->getMorphClass())
            ->where('model_id', $admin->getKey())
            ->whereNull('team_id')
            ->delete();
        if ($preserveStickiness) {
            $writer->withoutAffectingStickiness($revoke);
        } else {
            $revoke();
        }

        return [$before, $admin->isGlobalAdmin()];
    });

    try {
        $this->getJson('/test-admin-writer-revocation')->assertOk()->assertExactJson([true, false]);
    } finally {
        DB::purge($writerName);
    }
})->with(['ordinary write' => [false], 'stickiness preserved' => [true]]);

it('observes a super-admin revoked during a POST or Livewire update through the access contract', function (array $headers, bool $writerConnection, bool $preserveStickiness): void {
    config()->set('capell.roles.super_admin', 'render-admin');
    $admin = makeSitePermissionUserForTest();
    $admin->assignGlobalRole('render-admin');

    $access = new TraitUserAccess;

    $connection = DB::connection();
    $connection->forgetRecordModificationState();

    $writerName = DB::getDefaultConnection() . '::write';
    $writer = DB::connection($writerName);
    $writer->setPdo($connection->getPdo());

    Route::post('/test-access-revocation', function () use ($admin, $access, $writer, $writerConnection, $preserveStickiness): array {
        $before = $access->isGlobalAdministrator($admin);
        $revoke = function () use ($admin, $writer, $writerConnection): void {
            if (! $writerConnection) {
                $admin->removeRole('render-admin');

                return;
            }

            $writer->table('model_has_roles')
                ->where('model_type', $admin->getMorphClass())
                ->where('model_id', $admin->getKey())
                ->whereNull('team_id')
                ->delete();
        };

        if ($writerConnection && $preserveStickiness) {
            $writer->withoutAffectingStickiness($revoke);
        } else {
            $revoke();
        }

        return [$before, $access->isGlobalAdministrator($admin)];
    });

    try {
        $this->postJson('/test-access-revocation', [], $headers)->assertOk()->assertExactJson([true, false]);
    } finally {
        DB::purge($writerName);
    }
})->with([
    'POST removeRole' => [[], false, false],
    'Livewire removeRole' => [['X-Livewire' => 'true'], false, false],
    'Livewire writer' => [['X-Livewire' => 'true'], true, false],
    'Livewire writer, stickiness preserved' => [['X-Livewire' => 'true'], true, true],
    'POST writer, stickiness preserved' => [[], true, true],
]);

/** @param Closure(HasSitePermissionsTestUser): mixed $during */
function askAboutAnAdminDuringARequest(HasSitePermissionsTestUser $admin, Closure $during, string $method = 'GET'): array
{
    DB::connection()->forgetRecordModificationState();
    Route::match([$method], '/test-access-memory', fn (): array => (array) $during($admin));

    $response = resolve(Kernel::class)->handle(Request::create('/test-access-memory', $method));
    expect($response->getStatusCode())->toBe(200);

    return (array) json_decode((string) $response->getContent(), true);
}

function adminForAccessMemory(): HasSitePermissionsTestUser
{
    config()->set('capell.roles.super_admin', 'render-admin');
    $admin = makeSitePermissionUserForTest();
    $admin->assignGlobalRole('render-admin');

    return $admin;
}

/** How often the database is asked whether somebody holds the role for the whole account. */
function questionsAboutTheGlobalRole(Closure $during): int
{
    $asked = 0;
    DB::listen(static function (QueryExecuted $query) use (&$asked): void {
        $asked += preg_match('/^select exists\(select \* from .model_has_roles./', $query->sql);
    });
    $during();

    return $asked;
}

it('asks once who is a super admin although the request writes something else', function (string $method): void {
    $admin = adminForAccessMemory();
    Schema::create('access_memory_notes', static function (Blueprint $table): void {
        $table->id();
        $table->string('note');
    });

    $answer = askAboutAnAdminDuringARequest($admin, static function (HasSitePermissionsTestUser $admin): array {
        $held = [];
        $asked = questionsAboutTheGlobalRole(static function () use ($admin, &$held): void {
            foreach (range(1, 20) as $turn) {
                DB::table('access_memory_notes')->insert(['note' => 'turn ' . $turn]);
                DB::table('access_memory_notes')->where('id', 1)->update(['note' => 'again ' . $turn]);
                $held[] = $admin->isGlobalAdmin();
            }
        });

        return [$asked, array_values(array_unique($held))];
    }, $method);

    expect($answer)->toBe([1, [true]]);
})->with(['GET', 'POST']);

it('asks again once a role or its links are written, however that is done', function (string $way): void {
    $admin = adminForAccessMemory();
    $takeAway = match ($way) {
        'through the person' => static fn (): HasSitePermissionsTestUser => $admin->removeRole('render-admin'),
        'a delete query' => static fn () => DB::table('model_has_roles')->where('model_id', $admin->getKey())->delete(),
        'raw SQL' => static fn () => DB::statement('DELETE FROM model_has_roles WHERE model_id = ' . (int) $admin->getKey()),
        'SQL behind another statement' => static fn () => DB::unprepared("update access_memory set name = 'x'; delete from model_has_roles"),
        // MySQL takes no further question while the answer of a read waits, so there the read keeps its answer to itself.
        'SQL behind a read' => static fn () => DB::unprepared((in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'select 1 into @seen' : 'select 1') . '; delete from model_has_roles'),
        'an update of the link' => static fn () => DB::table('model_has_roles')->where('model_id', $admin->getKey())->update(['team_id' => 77]),
        'the role renamed by a query' => static fn () => DB::table('roles')->where('name', 'render-admin')->update(['name' => 'was-admin']),
        'the role renamed by a model' => static fn () => Role::findByName('render-admin', 'web')->update(['name' => 'was-admin']),
        default => static fn () => Role::findByName('render-admin', 'web')->delete(),
    };
    Schema::create('access_memory', static fn (Blueprint $table) => $table->string('name'));

    expect(askAboutAnAdminDuringARequest($admin, static function (HasSitePermissionsTestUser $admin) use ($takeAway): array {
        $before = [$admin->isGlobalAdmin(), $admin->isGlobalAdmin()];
        $takeAway();

        return [...$before, $admin->isGlobalAdmin(), $admin->isGlobalAdmin()];
    }))->toBe([true, true, false, false]);
})->with([
    'through the person', 'a delete query', 'raw SQL', 'SQL behind another statement', 'SQL behind a read', 'an update of the link',
    'the role renamed by a query', 'the role renamed by a model', 'the role deleted with its links',
]);

it('asks again after a transaction is undone', function (): void {
    $user = adminForAccessMemory();
    $user->removeRole('render-admin');

    expect(askAboutAnAdminDuringARequest($user, static function (HasSitePermissionsTestUser $user): array {
        $answers = [$user->isGlobalAdmin()];
        DB::beginTransaction();
        $user->assignGlobalRole('render-admin');
        $answers[] = $user->isGlobalAdmin();
        DB::rollBack();
        $answers[] = $user->isGlobalAdmin();

        return $answers;
    }))->toBe([false, true, false]);
});

it('asks again after another connection commits', function (): void {
    $admin = adminForAccessMemory();
    $writer = DB::connection(DB::getDefaultConnection() . '::write');
    $writer->setPdo(DB::connection()->getPdo());

    try {
        expect(askAboutAnAdminDuringARequest($admin, static function (HasSitePermissionsTestUser $admin) use ($writer): array {
            $answers = [$admin->isGlobalAdmin()];
            // As a second connection sees it: the change is written, and shows only after the commit.
            event(new TransactionBeginning($writer));
            $writer->statement('delete from model_has_roles where 1 = 0');
            $answers[] = $admin->isGlobalAdmin();
            DB::connection()->unprepared('delete from model_has_roles');
            event(new TransactionCommitted($writer));
            $answers[] = $admin->isGlobalAdmin();

            return $answers;
        }))->toBe([true, true, false]);
    } finally {
        DB::purge(DB::getDefaultConnection() . '::write');
    }
});

it('asks again after a request made inside another', function (): void {
    $admin = adminForAccessMemory();
    Schema::create('access_memory_notes', static fn (Blueprint $table) => $table->string('note'));
    Route::post('/test-access-inner', static fn (): int => DB::table('model_has_roles')->where('model_id', $admin->getKey())->delete());

    expect(askAboutAnAdminDuringARequest($admin, static function (HasSitePermissionsTestUser $admin): array {
        $outer = resolve('request');
        DB::table('access_memory_notes')->insert(['note' => 'written before']);
        $before = $admin->isGlobalAdmin();
        app()->handle(Request::create('/test-access-inner', Symfony\Component\HttpFoundation\Request::METHOD_POST));
        app()->instance('request', $outer);

        return [$before, $admin->isGlobalAdmin()];
    }))->toBe([true, false]);
});

it('asks again when a connection wrote without an event', function (): void {
    $admin = adminForAccessMemory();

    expect(askAboutAnAdminDuringARequest($admin, static function (HasSitePermissionsTestUser $admin): array {
        $before = $admin->isGlobalAdmin();
        $connection = DB::connection();
        $events = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();
        $connection->table('model_has_roles')->where('model_id', $admin->getKey())->delete();
        $connection->setEventDispatcher($events);

        return [$before, $admin->isGlobalAdmin()];
    }))->toBe([true, false]);
});

it('asks once for each person, site and request', function (): void {
    $admin = adminForAccessMemory();
    $other = makeSitePermissionUserForTest();
    [$site, $otherSite] = Site::factory()->count(2)->create()->all();

    $ask = static fn (HasSitePermissionsTestUser $admin): array => [
        $admin->isGlobalAdmin(),
        $other->isGlobalAdmin(),
        questionsAboutTheGlobalRole(static function () use ($admin, $site, $otherSite): void {
            foreach ([$site, $otherSite, $site] as $inUse) {
                PermissionTeamContext::run($inUse->getKey(), $admin->isGlobalAdmin(...), $admin);
            }
        }),
    ];

    expect(askAboutAnAdminDuringARequest($admin, $ask))->toBe([true, false, 2]);

    DB::table('model_has_roles')->where('model_id', $admin->getKey())->delete();

    expect(askAboutAnAdminDuringARequest($admin, $ask))->toBe([false, false, 2]);
});

it('starts anew with each queued job and Octane turn, also when they share a request', function (): void {
    $admin = adminForAccessMemory();
    $asked = 0;

    askAboutAnAdminDuringARequest($admin, function () use ($admin, &$asked): void {
        $asked = questionsAboutTheGlobalRole(static function () use ($admin): void {
            $admin->isGlobalAdmin();

            foreach (app()->tagged(Resettable::TAG) as $service) {
                if ($service instanceof AccessReadMemo) {
                    $service->flushOctaneState();
                }
            }

            $admin->isGlobalAdmin();
            $admin->isGlobalAdmin();
        });
    });

    expect($asked)->toBe(2);
});

it('keeps nothing outside a routed request, as in a command or a queued job', function (): void {
    $admin = adminForAccessMemory();
    app()->instance('request', Request::create('/'));

    expect(questionsAboutTheGlobalRole(static function () use ($admin): void {
        $admin->isGlobalAdmin();
        $admin->isGlobalAdmin();
    }))->toBe(2);
});

/** @return list<int|null> The sites a role is stored for; null is the whole account. */
function sitesARoleIsStoredFor(HasSitePermissionsTestUser $user, string $role): array
{
    return array_values(DB::table('model_has_roles')
        ->where('model_id', $user->getKey())
        ->where('role_id', Role::query()->where('name', $role)->valueOrFail('id'))
        ->pluck('team_id')
        ->map(static fn (mixed $id): ?int => is_numeric($id) ? (int) $id : null)
        // Sorted here: databases disagree on where a row without a site comes.
        ->sort()
        ->all());
}

// Site teams are off unless a site turns them on, so this is what an ordinary install does.
describe('without site teams', function (): void {
    beforeEach(function (): void {
        expect(resolve(PermissionRegistrar::class)->teams)->toBeFalse();

        $this->home = Site::factory()->createOne();
        $this->away = Site::factory()->createOne();
        $this->role = Role::query()->create(['name' => 'site-writer', 'guard_name' => 'web']);
        $this->user = makeSitePermissionUserForTest();
    });

    it('stores a role given for a site with that site, once', function (): void {
        $this->user->assignRoleForSite($this->home, 'site-writer');
        $this->user->assignRoleForSite($this->home, $this->role);

        expect(sitesARoleIsStoredFor($this->user, 'site-writer'))->toBe([$this->home->getKey()])
            ->and($this->user->getAllAssignedSiteIds()->all())->toBe([$this->home->getKey()])
            ->and($this->user->hasRole('site-writer'))->toBeTrue()
            ->and($this->user->hasRoleForSite($this->away, 'site-writer'))->toBeFalse();
    });

    it('gives the same role on a second site as well', function (): void {
        $this->user->assignRoleForSite($this->home, $this->role);
        $this->user->assignRoleForSite($this->away, $this->role);

        expect($this->user->getAllAssignedSiteIds()->all())->toEqualCanonicalizing([$this->home->getKey(), $this->away->getKey()]);
    });

    it('keeps every role to the site it was given for', function (): void {
        Role::findOrCreate('super_admin', 'web');

        $this->user->assignRoleForSite($this->home, 'super_admin');

        expect($this->user->isGlobalAdmin())->toBeFalse();
    });

    it('still stores a role for the whole account when the person already has it on a site', function (): void {
        $this->user->assignRoleForSite($this->home, $this->role);
        $this->user->assignGlobalRole('site-writer');

        expect(sitesARoleIsStoredFor($this->user, 'site-writer'))->toBe([null, $this->home->getKey()]);
    });

    it('takes a role away on one site and leaves the others', function (): void {
        $this->user->assignRoleForSite($this->home, $this->role);
        $this->user->assignRoleForSite($this->away, $this->role);

        $this->user->removeRoleForSite($this->home, 'site-writer');

        expect(sitesARoleIsStoredFor($this->user, 'site-writer'))->toBe([$this->away->getKey()]);
    });

    it('takes away a role an earlier release stored without its site', function (): void {
        DB::table('model_has_roles')->insert(['role_id' => $this->role->getKey(), 'model_type' => $this->user->getMorphClass(), 'model_id' => $this->user->getKey(), 'team_id' => null]);

        $this->user->removeRoleForSite($this->home, $this->role);

        expect(sitesARoleIsStoredFor($this->user, 'site-writer'))->toBe([]);
    });
});
