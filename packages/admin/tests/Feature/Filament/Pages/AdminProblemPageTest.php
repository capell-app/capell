<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

/** An editor who can open Pages but not Users. */
function actingAsPagesOnlyEditor(): void
{
    $role = Role::findOrCreate('editor', 'web');
    $role->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'));

    // The panel-user role is what lets this test user into the admin at all.
    Role::findOrCreate(Utils::getPanelUserRoleName(), 'web');

    test()->actingAs(test()->createUserWithRole(['editor', Utils::getPanelUserRoleName()], ['name' => 'Eddie Editor']));
}

it('keeps the sidebar and says in plain words what the role cannot open', function (): void {
    test()->createUserWithRole('super_admin', ['name' => 'Ada Admin']);
    actingAsPagesOnlyEditor();

    $response = test()->get(UserResource::getUrl('index'));

    $response->assertForbidden()
        ->assertSee('data-admin-problem="403"', escape: false)
        ->assertSee('fi-sidebar', escape: false)
        ->assertSee(__('capell-admin::problem.denied_title'))
        ->assertSee(__('capell-admin::problem.denied_message', ['role' => __('capell-admin::roles.editor.label')]))
        ->assertSee(__('capell-admin::problem.ask_one', ['name' => 'Ada Admin']))
        ->assertDontSee('>403<', escape: false);
});

it('keeps the sidebar when a record no longer exists', function (): void {
    test()->actingAsAdmin();

    $page = Page::factory()->createOne();
    $url = PageResource::getUrl('edit', ['record' => $page]);
    $page->forceDelete();

    test()->get($url)
        ->assertNotFound()
        ->assertSee('data-admin-problem="404"', escape: false)
        ->assertSee('fi-sidebar', escape: false)
        ->assertSee(__('capell-admin::problem.missing_title'));
});

it('leaves JSON requests to the stock error response', function (): void {
    actingAsPagesOnlyEditor();

    test()->getJson(UserResource::getUrl('index'))
        ->assertForbidden()
        ->assertDontSee('data-admin-problem', escape: false);
});

it('shows no breadcrumbs on a list screen but keeps them on an edit screen', function (): void {
    test()->actingAsAdmin();

    $page = Page::factory()->createOne();

    test()->get(PageResource::getUrl('index'))
        ->assertOk()
        ->assertDontSee('fi-breadcrumbs', escape: false);

    test()->get(PageResource::getUrl('edit', ['record' => $page]))
        ->assertOk()
        ->assertSee('fi-breadcrumbs', escape: false);
});
