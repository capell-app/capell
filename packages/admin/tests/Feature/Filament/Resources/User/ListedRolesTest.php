<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Users\ListedRoles;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class]);
    $this->harbour = Site::factory()->createOne(['name' => 'Harbour']);
    $this->choir = Site::factory()->createOne(['name' => 'Choir']);

    foreach (['super_admin', 'editor', 'author', 'panel_user'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

afterEach(function (): void {
    auth()->logout();
    listedRolesKeptPerSite(false);
});

function listedRolesKeptPerSite(bool $perSite, ?Site $selected = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $selected?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

/** @param list<array{0: string, 1: Site|null}> $held role and the site it is held on, null for the whole account */
function listedPerson(array $held): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();

    foreach ($held as [$role, $site]) {
        DB::table('model_has_roles')->insert([
            'role_id' => Role::query()->where('name', $role)->whereNull('team_id')->valueOrFail('id'),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => $site?->getKey(),
        ]);
    }

    return $person;
}

function editorsTile(): string
{
    Cache::flush();
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => UserResource::class])->html();
    preg_match('/stat-label"[^>]*>\s*Editors\s*<.*?stat-value"[^>]*>\s*(.*?)\s*</s', $html, $tile);

    return $tile[1] ?? 'no tile';
}

it('shows a super admin every role someone holds, once, on whichever site', function (bool $perSite): void {
    $viewer = listedPerson([['super_admin', null]]);
    $onBothSites = listedPerson([['panel_user', null], ['editor', $this->harbour], ['editor', $this->choir], ['author', $this->choir]]);
    $withoutRole = listedPerson([]);
    $editor = Role::query()->where('name', 'editor')->valueOrFail('id');

    listedRolesKeptPerSite($perSite);
    test()->actingAs($viewer);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('roles.name', ['author', 'editor'], $onBothSites)
        ->assertTableColumnStateSet('roles.name', ['super_admin'], $viewer)
        ->assertTableColumnStateSet('roles.name', null, $withoutRole)
        ->filterTable('roles', $editor)
        ->assertCanSeeTableRecords([$onBothSites])
        ->assertCanNotSeeTableRecords([$viewer, $withoutRole]);
    expect(editorsTile())->toBe('1');
})->with(['one set of roles for every site' => false, 'roles kept per site' => true]);

it('tells someone who works on one site nothing about roles on another', function (bool $perSite): void {
    Role::findByName('author', 'web')->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'web'));
    $viewer = listedPerson([['author', $this->harbour]]);
    $colleague = listedPerson([['author', $this->harbour], ['editor', $this->choir]]);
    $madeForChoir = Role::query()->create(['name' => 'choir_master', 'guard_name' => 'web']);
    DB::table('roles')->where('id', $madeForChoir->getKey())->update(['team_id' => $this->choir->getKey()]);

    listedRolesKeptPerSite($perSite, $this->harbour);
    test()->actingAs($viewer);

    Livewire::test(ListUsers::class)
        ->assertTableColumnStateSet('roles.name', ['author'], $colleague)
        ->filterTable('roles', Role::query()->where('name', 'editor')->valueOrFail('id'))
        ->assertCanNotSeeTableRecords([$colleague]);
    expect(editorsTile())->toBe('0')
        ->and(ListedRoles::options($viewer))->toContain('Author')->not->toHaveKey($madeForChoir->getKey());
})->with(['one set of roles for every site' => false, 'roles kept per site' => true]);

it('finds nobody by the sign-in role, which the list never shows, when its number is put in the address', function (bool $perSite): void {
    $viewer = listedPerson([['super_admin', null]]);
    $signsIn = listedPerson([['panel_user', null], ['editor', $this->harbour]]);

    listedRolesKeptPerSite($perSite);
    test()->actingAs($viewer);

    Livewire::withQueryParams(['filters' => ['roles' => ['value' => Role::query()->where('name', 'panel_user')->valueOrFail('id')]]])
        ->test(ListUsers::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->assertCanNotSeeTableRecords([$signsIn]);
})->with(['one set of roles for every site' => false, 'roles kept per site' => true]);

it('reads the roles of everyone on the page at once', function (): void {
    $viewer = listedPerson([['super_admin', null]]);
    $people = array_map(static fn (): Person => listedPerson([['editor', test()->harbour]]), range(1, 6));
    test()->actingAs($viewer);

    DB::enableQueryLog();
    $names = ListedRoles::namesFor([$viewer, ...$people], $viewer);
    $queries = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'as ' . DB::getQueryGrammar()->wrap('person')));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($names[(string) $people[5]->getKey()])->toBe(['editor']);
});
