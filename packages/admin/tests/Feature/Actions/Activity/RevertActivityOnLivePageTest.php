<?php

declare(strict_types=1);

use Capell\Admin\Actions\Activity\RevertActivityAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses()->group('admin');

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;

    $this->site = Site::factory()->withTranslations()->create();
    $this->person = TeamScopedPanelUser::query()->create(['name' => 'Site author', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')]);

    $this->page = Page::factory()->site($this->site)->create();
    $this->translation = Translation::factory()->translatable($this->page)->language(Language::factory()->createOne())
        ->create(['title' => 'Words an editor published']);

    $titleChange = activity()
        ->performedOn($this->translation)
        ->event('updated')
        ->withProperties([
            'old' => ['title' => 'Earlier words'],
            'attributes' => ['title' => 'Words an editor published'],
        ])
        ->log('updated translation');

    assert($titleChange instanceof Activity);

    // Read again from the database, so that each case decides on the page as it is stored by then.
    $this->titleChange = $titleChange->newQuery()->findOrFail($titleChange->getKey());

    // Until the publish right exists on an install, whoever may edit a page may publish it. Here it exists.
    $this->publish = Permission::query()->firstOrCreate(['name' => CapellPermission::PublishPage->name(), 'guard_name' => 'web']);

    // May edit pages and undo logged changes, but may not publish.
    $this->author = Role::query()->firstOrCreate(['name' => 'reverting-author', 'guard_name' => 'web']);
    $this->author->syncPermissions(array_map(
        fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']),
        ['View:Page', 'Update:Page', CapellPermission::RevertActivityLog->name()],
    ));

    setPermissionsTeamId(null);
});

afterEach(function (): void {
    setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});

it('does not put back the words of a page visitors see for somebody who may edit it but not publish it', function (): void {
    Page::query()->whereKey($this->page->getKey())->update(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $this->person->assignRoleForSite($this->site, $this->author);
    setPermissionsTeamId($this->site->getKey());
    test()->actingAs($this->person);

    $result = RevertActivityAction::run($this->titleChange);

    expect($result->successful)->toBeFalse()
        ->and($result->messageKey)->toBe('capell-admin::activity.revert_unauthorized')
        ->and($this->translation->fresh()->title)->toBe('Words an editor published');
});

it('puts back the words of a page visitors see for somebody who may publish it', function (): void {
    Page::query()->whereKey($this->page->getKey())->update(['visible_from' => now()->subDay(), 'visible_until' => null]);

    $this->author->givePermissionTo($this->publish);
    $this->person->assignRoleForSite($this->site, $this->author);
    setPermissionsTeamId($this->site->getKey());
    test()->actingAs($this->person);

    $result = RevertActivityAction::run($this->titleChange);

    expect($result->successful)->toBeTrue()
        ->and($this->translation->fresh()->title)->toBe('Earlier words');
});

it('puts back the words of a page visitors do not see yet for somebody who may only edit it', function (): void {
    Page::query()->whereKey($this->page->getKey())->update(['visible_from' => PublishSentinel::draftValue(), 'visible_until' => null]);

    $this->person->assignRoleForSite($this->site, $this->author);
    setPermissionsTeamId($this->site->getKey());
    test()->actingAs($this->person);

    $result = RevertActivityAction::run($this->titleChange);

    expect($result->successful)->toBeTrue()
        ->and($this->translation->fresh()->title)->toBe('Earlier words');
});
