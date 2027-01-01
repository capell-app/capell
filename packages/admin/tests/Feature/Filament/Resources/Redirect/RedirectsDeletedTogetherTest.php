<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it('keeps the redirect of a live page when somebody who may not publish deletes several for good', function (bool $mayPublish): void {
    $site = Site::factory()->withTranslations()->createOne();
    $language = $site->siteDomains->first()->language;
    $page = Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $redirect = PageUrl::factory()->manualRedirect()->site($site)->language($language);
    $ofLivePage = $redirect->page($page)->createOne(['url' => '/old-address', 'target_url' => '/new']);
    $loose = $redirect->createOne(['url' => '/campaign', 'target_url' => '/new', 'pageable_type' => null, 'pageable_id' => null]);
    PageUrl::query()->whereKey([$ofLivePage->getKey(), $loose->getKey()])->update(['deleted_at' => now()]);

    $publish = Permission::findOrCreate(CapellPermission::PublishPage->name(), 'web');
    $role = Role::query()->firstOrCreate(['name' => 'redirect-keeper', 'guard_name' => 'web']);
    $role->syncPermissions([
        ...array_map(static fn (string $name): Spatie\Permission\Contracts\Permission => Permission::findOrCreate($name, 'web'), ['ViewAny:PageUrl', 'View:PageUrl', 'Delete:PageUrl', 'DeleteAny:PageUrl', 'ForceDelete:PageUrl', 'ForceDeleteAny:PageUrl', 'ViewAny:Page', 'View:Page', 'Update:Page']),
        ...($mayPublish ? [$publish] : []),
    ]);
    $person = TeamScopedPanelUser::query()->create(['name' => 'Sam', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);
    $person->assignRoleForSite($site, $role);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    test()->actingAs($person->refresh());

    Livewire::test(ManageRedirects::class)
        ->filterTable('trashed', true)
        ->callTableBulkAction('forceDelete', [$ofLivePage->getKey(), $loose->getKey()]);

    $left = PageUrl::query()->withTrashed()->whereKey([$ofLivePage->getKey(), $loose->getKey()])->pluck('id')->all();

    expect($left)->toBe($mayPublish ? [] : [$ofLivePage->getKey()]);
})->with(['may not publish' => [false], 'may publish' => [true]]);
