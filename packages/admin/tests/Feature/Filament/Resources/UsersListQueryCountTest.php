<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class]);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $this->administrator = Role::query()->where('name', RolePreset::Administrator->roleName())->where('guard_name', 'web')->firstOrFail();

    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'] as $ability) {
        $this->administrator->givePermissionTo(Permission::findOrCreate($ability . ':User', 'web'));
    }

    $this->owner = Role::query()->create(['name' => 'site_owner', 'guard_name' => 'web']);
    $this->owner->syncPermissions([...$this->administrator->permissions()->get(), Permission::findOrCreate('Delete:Site', 'web')]);

    $this->site = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    usersListRolesPerSite(false);
});

function usersListRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? test()->site->getKey() : null);
    $registrar->forgetCachedPermissions();
}

function usersListPerson(Role $role): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    DB::table('model_has_roles')->insert([
        'role_id' => $role->getKey(),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => test()->site->getKey(),
    ]);

    return $person;
}

/** Make the current request a Livewire update, where answers about people are kept. */
function usersListRequest(): void
{
    $request = Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST);
    $request->headers->set('X-Livewire', 'true');
    $request->setRouteResolver(static fn (): Route => new Route('POST', '/livewire/update', []));
    $request->setUserResolver(static fn () => auth()->user());

    app()->instance('request', $request);
}

/** Render the Users list as a Livewire update and count its queries. */
function usersListQueries(Person $viewer, bool $afterAWrite): int
{
    test()->actingAs($viewer);

    foreach (DB::getConnections() as $connection) {
        $connection->forgetRecordModificationState();
    }

    usersListRequest();

    if ($afterAWrite) {
        $viewer->newQuery()->whereKey($viewer->getKey())->update(['name' => 'Renamed']);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListUsers::class)->assertSuccessful();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $queries;
}

it('compares nine people without a pile of queries for each', function (bool $perSite, bool $stronger, bool $afterAWrite, int $most): void {
    $viewer = usersListPerson($this->administrator);

    for ($others = 0; $others < 8; $others++) {
        usersListPerson($stronger ? $this->owner : $this->administrator);
    }

    usersListRolesPerSite($perSite);

    expect(usersListQueries($viewer, $afterAWrite))->toBeLessThanOrEqual($most);
})->with([
    // The last number is the most queries the list may run.
    // An administrator of certain sites may invite people, which is looked up once for the list: some 20 queries, however many people it shows.
    'equal roles, shared by every site' => [false, false, false, 205],
    'stronger roles, shared by every site' => [false, true, false, 220],
    'equal roles, per site' => [true, false, false, 215],
    'stronger roles, per site' => [true, true, false, 230],
    'equal roles, shared by every site, after a write' => [false, false, true, 315],
    'stronger roles, shared by every site, after a write' => [false, true, true, 355],
    'equal roles, per site, after a write' => [true, false, true, 330],
    'stronger roles, per site, after a write' => [true, true, true, 370],
]);

it('looks up what the viewer may do once, however many invitations are waiting', function (bool $perSite): void {
    $viewer = usersListPerson($this->administrator);
    $invited = [usersListPerson($this->administrator), usersListPerson($this->administrator)];

    foreach ($invited as $person) {
        InvitationPasswordBroker::broker()->createToken($person);
    }

    usersListRolesPerSite($perSite);
    test()->actingAs($viewer);
    usersListRequest();

    $queries = array_map(static function (Person $person) use ($viewer): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(ResendUserInvitationAction::canResend($person, $viewer))->toBeTrue();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $log;
    }, $invited);

    // What is left for the second person is about that person: their roles, permissions and invitation.
    expect(count($queries[1]))->toBeLessThanOrEqual(23, implode(PHP_EOL, $queries[1]));
})->with(['shared by every site' => false, 'per site' => true]);
