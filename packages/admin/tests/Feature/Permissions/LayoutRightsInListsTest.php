<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Layouts\BuildLayoutDeletionImpactAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\AskedTogether;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const SEEING_A_LAYOUT = ['view', 'editContent', 'replicate'];
const CHANGING_A_LAYOUT = ['update', 'editLayout', 'delete', 'restore', 'forceDelete'];

beforeEach(function (): void {
    config(['auth.providers.users.model' => TeamScopedPanelUser::class]);
    listRolesPerSite(true);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $layoutRights = ['view_any', 'view', 'create', 'update', 'delete', 'delete_any', 'restore', 'restore_any', 'force_delete', 'force_delete_any', 'replicate'];
    roleHolding('manager', [...array_map(ResourceEnum::Layout->permission(...), $layoutRights), CapellPermission::UpdateOwnSite->name()]);
    roleHolding('reader', [ResourceEnum::Layout->permission('view_any'), ResourceEnum::Layout->permission('view')]);

    $this->alpha = Site::factory()->withTranslations()->createOne();
    $this->beta = Site::factory()->withTranslations()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    listRolesPerSite(false);
});

function listRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

/** @param  list<string>  $permissions */
function roleHolding(string $name, array $permissions): void
{
    Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'])->syncPermissions(array_map(
        static fn (string $permission): PermissionContract => Permission::findOrCreate($permission, 'web'),
        $permissions,
    ));
}

/** @param  array<string, string>  $roles  the role held on each site, or on "every site" */
function personWithLayoutRoles(array $roles, ?string $open): TeamScopedPanelUser
{
    $person = TeamScopedPanelUser::query()->create(['name' => 'Sam', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);

    foreach ($roles as $site => $role) {
        $site === 'every site' ? $person->assignGlobalRole($role) : $person->assignRoleForSite(test()->{$site}, $role);
    }

    $registrar = resolve(PermissionRegistrar::class);
    $registrar->forgetCachedPermissions();
    $registrar->setPermissionsTeamId($open === null ? null : test()->{$open}->getKey());

    test()->actingAs($person->refresh());

    return $person;
}

/** @return array<string, Layout> */
function oneLayoutOfEachKind(): array
{
    $layouts = [
        'of alpha' => Layout::factory()->site(test()->alpha)->createOne(),
        'of beta' => Layout::factory()->site(test()->beta)->createOne(),
        'of no site, unused' => Layout::factory()->createOne(['site_id' => null]),
        'of no site, used by beta' => Layout::factory()->createOne(['site_id' => null]),
    ];
    Page::factory()->site(test()->beta)->layout($layouts['of no site, used by beta'])->withTranslations()->create();

    return $layouts;
}

/**
 * Runs this inside one request, as a screen does, with the layouts read together as its list reads them.
 *
 * @template TResult
 *
 * @param  array<string, Layout>  $layouts
 * @param  Closure(array<string, Layout>): TResult  $during
 * @return TResult|null
 */
function duringOneRequest(array $layouts, Closure $during): mixed
{
    $result = null;
    $path = 'layout-rights-' . bin2hex(random_bytes(6));

    Route::get($path, static function () use ($layouts, $during, &$result): string {
        $rows = array_map(static fn (Layout $layout): Layout => Layout::query()->whereKey($layout->getKey())->firstOrFail(), $layouts);
        AskedTogether::rows($rows);
        $result = $during($rows);

        return 'done';
    });

    test()->get('/' . $path)->assertOk();

    return $result;
}

/** What somebody may do with a layout, in one word. Any other mix of rights is spelled out. */
function rightsOn(TeamScopedPanelUser $person, Layout $layout): string
{
    $held = array_values(array_filter(
        [...SEEING_A_LAYOUT, ...CHANGING_A_LAYOUT],
        static fn (string $ability): bool => Gate::forUser($person)->allows($ability, $layout),
    ));

    return match ($held) {
        [...SEEING_A_LAYOUT, ...CHANGING_A_LAYOUT] => 'everything',
        SEEING_A_LAYOUT => 'use',
        ['view'] => 'view',
        [] => 'nothing',
        default => implode(', ', $held),
    };
}

dataset('people', [
    // Roles per site?, the roles held, the open site, the rights on each layout, the sites they may open from the list.
    'an administrator of everything' => [true, ['every site' => 'super_admin'], null, ['everything', 'everything', 'everything', 'everything'], ['of alpha', 'of beta']],
    'a person with one site' => [true, ['alpha' => 'manager'], 'alpha', ['everything', 'nothing', 'everything', 'use'], ['of alpha']],
    'a person with several sites' => [true, ['alpha' => 'manager', 'beta' => 'manager'], 'alpha', ['everything', 'nothing', 'everything', 'everything'], ['of alpha']],
    'a person with no site' => [true, [], 'alpha', ['nothing', 'nothing', 'nothing', 'nothing'], null],
    'a manager of one site who reads another, which is open' => [true, ['alpha' => 'manager', 'beta' => 'reader'], 'beta', ['nothing', 'view', 'view', 'view'], []],
    'a manager of a site that is not open' => [true, ['alpha' => 'manager'], 'beta', ['nothing', 'nothing', 'nothing', 'nothing'], null],
    'one set of roles, an administrator of everything' => [false, ['every site' => 'super_admin'], null, ['everything', 'everything', 'everything', 'everything'], ['of alpha', 'of beta']],
    'one set of roles, a person with one site' => [false, ['alpha' => 'manager'], null, ['everything', 'nothing', 'everything', 'use'], ['of alpha']],
    'one set of roles, a person with several sites' => [false, ['alpha' => 'manager', 'beta' => 'manager'], null, ['everything', 'everything', 'everything', 'everything'], ['of alpha', 'of beta']],
    'one set of roles, a person with a role and no site' => [false, ['every site' => 'manager'], null, ['nothing', 'nothing', 'everything', 'use'], []],
]);

it('gives each person their own rights on each layout of a list', function (bool $perSite, array $roles, ?string $open, array $rights, ?array $links): void {
    listRolesPerSite($perSite);
    $layouts = oneLayoutOfEachKind();
    $person = personWithLayoutRoles($roles, $open);

    expect(duringOneRequest($layouts, static fn (array $rows): array => [
        array_map(static fn (Layout $layout): string => rightsOn($person, $layout), $rows),
        BuildLayoutDeletionImpactAction::run($rows['of alpha'])->authoritative,
    ]))->toBe([
        array_combine(array_keys($layouts), $rights),
        // Only somebody with every site knows that a layout without pages is not used at all.
        $roles === ['every site' => 'super_admin'],
    ]);
})->with('people');

it('offers the site of a layout only to somebody who may change that site', function (bool $perSite, array $roles, ?string $open, array $rights, ?array $links): void {
    listRolesPerSite($perSite);
    $layouts = oneLayoutOfEachKind();
    personWithLayoutRoles($roles, $open);
    $list = Livewire::test(ListLayouts::class);

    if ($links === null) {
        $list->assertForbidden();

        return;
    }

    foreach (array_combine(array_keys($layouts), $rights) as $kind => $right) {
        if ($right === 'nothing') {
            $list->assertCanNotSeeTableRecords([$layouts[$kind]]);

            continue;
        }

        $link = TestAction::make('edit-site')->table($layouts[$kind]);
        in_array($kind, $links, true) ? $list->assertActionVisible($link) : $list->assertActionHidden($link);
    }
})->with('people');

it('answers for the person and the open site it is asked about, within one request', function (): void {
    $layouts = oneLayoutOfEachKind();
    $reader = personWithLayoutRoles(['beta' => 'reader'], 'beta');
    $manager = personWithLayoutRoles(['alpha' => 'manager', 'beta' => 'reader'], 'alpha');

    expect(duringOneRequest($layouts, static fn (array $rows): array => [
        rightsOn($manager, $rows['of alpha']),
        rightsOn($reader, $rows['of alpha']),
        PermissionTeamContext::run(test()->beta->getKey(), static fn (): array => [
            rightsOn($manager, $rows['of alpha']),
            rightsOn($manager, $rows['of beta']),
        ], $manager),
        rightsOn($manager, $rows['of alpha']),
    ]))->toBe(['everything', 'nothing', ['nothing', 'view'], 'everything']);
});

it('takes a right away at once, in the same request and in the next', function (bool $perSite, Closure $takeAway): void {
    listRolesPerSite($perSite);
    $layouts = oneLayoutOfEachKind();
    $person = personWithLayoutRoles(['alpha' => 'manager'], $perSite ? 'alpha' : null);
    $ask = static fn (array $rows): string => rightsOn($person, $rows['of alpha']);

    expect(duringOneRequest($layouts, static function (array $rows) use ($ask, $person, $takeAway): array {
        $before = $ask($rows);
        $takeAway($person);

        return [$before, $ask($rows)];
    }))->toBe(['everything', 'nothing'])
        ->and(duringOneRequest($layouts, $ask))->toBe('nothing');
})->with([true, false])->with([
    'by the screen for people' => [static fn (TeamScopedPanelUser $person) => TeamScopedPanelUser::query()->whereKey($person->getKey())->firstOrFail()->removeRoleForSite(test()->alpha, 'manager')],
    'by a query' => [static fn (TeamScopedPanelUser $person) => DB::table('model_has_roles')->where('model_id', $person->getKey())->delete()],
]);

it('takes back a right that was given in a change that did not go through', function (): void {
    $layouts = oneLayoutOfEachKind();
    $person = personWithLayoutRoles(['beta' => 'reader'], 'alpha');

    expect(duringOneRequest($layouts, static function (array $rows) use ($person): array {
        $answers = [rightsOn($person, $rows['of alpha'])];
        DB::beginTransaction();
        $person->assignRoleForSite(test()->alpha, 'manager');
        $answers[] = rightsOn($person, $rows['of alpha']);
        DB::rollBack();
        $answers[] = rightsOn($person, $rows['of alpha']);

        return $answers;
    }))->toBe(['nothing', 'everything', 'nothing']);
});

it('asks the database as often for fifty layouts as for ten', function (bool $perSite, array $roles, array $sites): void {
    listRolesPerSite($perSite);
    $person = personWithLayoutRoles($roles, $perSite && ! array_key_exists('every site', $roles) ? 'alpha' : null);
    $asked = [];

    foreach ([10, 50] as $count) {
        auth()->logout();

        for ($row = Layout::query()->count(); $row < $count; $row++) {
            $site = $sites[$row % count($sites)];
            $layout = Layout::factory()->createOne(['site_id' => $site === null ? null : test()->{$site}->getKey()]);
            Page::factory()->site(test()->alpha)->layout($layout)->create();
        }

        test()->actingAs(TeamScopedPanelUser::query()->whereKey($person->getKey())->firstOrFail());
        $list = Livewire::test(ListLayouts::class)->assertOk()->set('tableRecordsPerPage', 50)->assertOk()->assertCountTableRecords($count);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $list->call('$refresh')->assertOk();
        $asked[$count] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect($asked[50])->toBeLessThanOrEqual($asked[10] + 5, sprintf('%d queries for 10 layouts, %d for 50', $asked[10], $asked[50]));
})->with([
    'an administrator of everything' => [true, ['every site' => 'super_admin'], ['alpha', 'beta', null]],
    'a manager of one site' => [true, ['alpha' => 'manager'], ['alpha', null]],
    'a manager of several sites' => [true, ['alpha' => 'manager', 'beta' => 'manager'], ['alpha', null]],
    'one set of roles, a manager of one site' => [false, ['alpha' => 'manager'], ['alpha', null]],
    'one set of roles, a manager of several sites' => [false, ['alpha' => 'manager', 'beta' => 'manager'], ['alpha', 'beta', null]],
]);
