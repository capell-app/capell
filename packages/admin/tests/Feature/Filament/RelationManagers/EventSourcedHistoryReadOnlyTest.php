<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Enums\RecordActionsPosition;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('admin');

it('tells somebody who may not restore a version why, and whom to ask', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->createOne(['visible_from' => now()->addYears(100)]);
    $person = TeamScopedPanelUser::query()->create(['name' => 'Site author', 'email' => 'author@example.test', 'password' => bcrypt('password')]);
    $role = Role::query()->firstOrCreate(['name' => 'history-reader', 'guard_name' => 'web']);
    $role->syncPermissions(array_map(
        fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']),
        ['ViewAny:Page', 'View:Page', 'Update:Page'],
    ));
    $person->assignRoleForSite($site, $role);
    setPermissionsTeamId($site->getKey());
    test()->actingAs($person);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction(EditPage::VERSION_HISTORY_ACTION)
        ->assertMountedActionModalSee(__('capell-admin::event-sourcing.version_history_read_only'));
});

afterEach(function (): void {
    setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

it('puts the buttons of a version in front of its columns, where a phone shows them', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();

    $table = Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])
        ->instance()
        ->getTable();

    expect($table->getRecordActionsPosition())->toBe(RecordActionsPosition::BeforeColumns);
});
