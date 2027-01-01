<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SharedLayoutUse;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

const LAYOUT_CHANGES = ['update', 'editLayout', 'delete', 'restore', 'forceDelete'];

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => TeamScopedPanelUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->alpha = Site::factory()->withTranslations()->createOne();
    $this->beta = Site::factory()->withTranslations()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** A layout that belongs to no site, with a page of each of these sites on it. */
function layoutSharedBy(Site ...$sites): Layout
{
    $layout = Layout::factory()->createOne(['site_id' => null]);

    foreach ($sites as $site) {
        Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    }

    return $layout;
}

/** A role somebody made by hand, which may do everything with layouts. */
function designer(): Role
{
    $role = Role::query()->firstOrCreate(['name' => 'designer', 'guard_name' => 'web']);
    $role->syncPermissions([...array_map(
        static fn (string $affix): Spatie\Permission\Contracts\Permission => Permission::findOrCreate(ResourceEnum::Layout->permission($affix), 'web'),
        ['view_any', 'view', 'create', 'update', 'delete', 'delete_any', 'restore', 'restore_any', 'force_delete', 'force_delete_any', 'replicate'],
    )]);

    return $role;
}

/** @param  list<array{Site, Role}>  $roles  the first site is the one that is open */
function signInWith(array $roles): TeamScopedPanelUser
{
    $person = TeamScopedPanelUser::query()->create(['name' => 'Sam', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);

    foreach ($roles as [$site, $role]) {
        $person->assignRoleForSite($site, $role);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($roles[0][0]->getKey());

    test()->actingAs($person->refresh());

    return $person;
}

it('closes a shared layout to somebody without a site that uses it, and lets them see it and edit its content', function (): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    $person = signInWith([[$this->alpha, designer()]]);

    foreach (LAYOUT_CHANGES as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBeFalse($ability);
    }

    foreach (['view', 'editContent', 'replicate'] as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBeTrue($ability);
    }
});

it('keeps a shared layout open while only sites of theirs use it', function (Closure $layout): void {
    $layout = $layout($this->alpha);
    $person = signInWith([[$this->alpha, designer()]]);

    foreach (LAYOUT_CHANGES as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBeTrue($ability);
    }
})->with([
    'pages of their own site' => [layoutSharedBy(...)],
    'no page at all' => [static fn (Site $own): Layout => layoutSharedBy()],
    "the layout is their own site's" => [static fn (Site $own): Layout => Layout::factory()->site($own)->createOne()],
]);

it('counts a page in the bin, which can come back', function (): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    Page::query()->where('site_id', $this->beta->getKey())->firstOrFail()->delete();

    expect(Gate::forUser(signInWith([[$this->alpha, designer()]]))->allows('update', $layout))->toBeFalse();
});

it('does not count a site that is deleted', function (): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    $this->beta->delete();
    $person = signInWith([[$this->alpha, designer()]]);

    foreach (LAYOUT_CHANGES as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBeTrue($ability);
    }
});

it('asks for the right on each site that uses the layout, whichever of them is open', function (bool $mayChangeThere): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    $there = $mayChangeThere ? designer() : Role::query()->where('name', RolePreset::Author->roleName())->firstOrFail();
    $person = signInWith([[$this->alpha, designer()], [$this->beta, $there]]);

    foreach (LAYOUT_CHANGES as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBe($mayChangeThere, $ability);
    }
})->with(['a designer on both' => [true], 'an author on the other one' => [false]]);

it('leaves an owner and an install with one site as they were', function (bool $owner): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);

    if ($owner) {
        $person = TeamScopedPanelUser::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-used']);
        $person->assignGlobalRole('super_admin');
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        $person->refresh();
    } else {
        $this->beta->forceDelete();
        $person = signInWith([[$this->alpha, designer()]]);
    }

    foreach (LAYOUT_CHANGES as $ability) {
        expect(Gate::forUser($person)->allows($ability, $layout))->toBeTrue($ability);
    }
})->with(['an owner' => [true], 'one site' => [false]]);

it('lets an editor and an author of one site save their own page on a shared layout', function (RolePreset $preset): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    $page = $layout->pages()->where('site_id', $this->alpha->getKey())->firstOrFail();
    $person = signInWith([[$this->alpha, Role::query()->where('name', $preset->roleName())->firstOrFail()]]);
    $page->forceFill(['created_by' => $person->getKey()])->saveQuietly();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertOk()
        ->fillForm(['name' => 'Opening hours'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->layout_id)->toBe($layout->getKey());
})->with(['editor' => [RolePreset::Editor], 'author' => [RolePreset::Author]]);

it('says that other sites use the layout where its screen is closed', function (string $language, string $sentence): void {
    $layout = layoutSharedBy($this->alpha, $this->beta);
    signInWith([[$this->alpha, designer()]]);
    app()->setLocale($language);

    Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->assertForbidden();
    expect(static fn () => LayoutResource::authorizeEdit($layout))->toThrow(AuthorizationException::class, $sentence);
})->with([['en', 'Other sites use this too. Ask an administrator.'], ['de', 'Auch andere Websites verwenden das. Bitten Sie einen Administrator.']]);

it('keeps a layout that another site uses when several are handled at once, and says why', function (string $action, bool $inBin): void {
    $theirs = layoutSharedBy($this->beta);
    $free = layoutSharedBy();
    Layout::query()->whereKey([$theirs->getKey(), $free->getKey()])->update(['deleted_at' => $inBin ? now() : null]);
    signInWith([[$this->alpha, designer()]]);

    Livewire::test(ListLayouts::class)
        ->filterTable('trashed', true)
        ->callTableBulkAction($action, [$theirs->getKey(), $free->getKey()]);

    $state = static fn (Layout $layout): string => match (Layout::query()->withTrashed()->whereKey($layout->getKey())->first()?->trashed()) {
        null => 'gone', true => 'in the bin', false => 'there',
    };

    expect($state($theirs))->toBe($inBin ? 'in the bin' : 'there')
        ->and($state($free))->toBe(['delete' => 'in the bin', 'restore' => 'there', 'forceDelete' => 'gone'][$action]);

    $said = FilamentNotificationSnapshots::pull()->map(static fn (Notification $notification): string => $notification->getTitle() . ' ' . $notification->getBody())->implode(' ');
    expect($said)->toContain('Other sites use this too');
})->with(['delete' => ['delete', false], 'restore' => ['restore', true], 'delete for good' => ['forceDelete', true]]);

it('asks the database as often for a long list of shared layouts as for a short one', function (): void {
    designer();
    $asked = [];
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries += in_array(SharedLayoutUse::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true) ? 1 : 0;
    });

    // The first visit of all sets up the roles, so the short list is opened twice.
    foreach ([3, 3, 30] as $count) {
        DB::beginTransaction();

        for ($i = 0; $i < $count; $i++) {
            layoutSharedBy($this->alpha, $this->beta);
        }

        signInWith([[$this->alpha, designer()]]);
        $queries = 0;
        Livewire::test(ListLayouts::class)->set('tableRecordsPerPage', 50)->assertOk();
        $asked[$count] = $queries;
        auth()->logout();
        DB::rollBack();
    }

    expect($asked[30])->toBe($asked[3])->and($asked[3])->toBeGreaterThan(0);
});
