<?php

declare(strict_types=1);

use Capell\Admin\Exceptions\ResourcePageViewReplacementException;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\SitemapPage;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Capell\Admin\Tests\Fixtures\Filament\Pages\PageRenderingItsOwnView;
use Capell\Admin\Tests\Fixtures\Filament\Pages\PageSettingItsViewOnMount;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Support\SiteScopedUserFactory;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Policies\UserPolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    View::addNamespace('host-admin', __DIR__ . '/../../../Fixtures/views');
    CapellAdmin::replacePageView(EditUser::class, 'host-admin::host-edit-user');
});

afterEach(function (): void {
    resolve(ResourcePageViewRegistry::class)->forget(EditUser::class);
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('renders the host view with the record the page loaded', function (): void {
    test()->actingAsAdmin();
    $user = UserFactory::new()->createOne(['name' => 'Ada Host']);

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('data-host-edit-user')
        ->assertSee('Host view for Ada Host')
        ->assertDontSeeHtml('fi-page-header-main-ctn');
});

it('keeps the page saving through its own action and the host view after the update', function (): void {
    test()->actingAsAdmin();
    $user = UserFactory::new()->createOne(['name' => 'Before Save']);

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->fillForm(['name' => 'After Save', 'email' => $user->email])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSeeHtml('data-host-edit-user');

    expect($user->fresh()?->name)->toBe('After Save');
});

it('keeps the page refusing a same-site user the actor may not edit', function (): void {
    [$site] = siteScopedUsersForReplacement();
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user']);
    $target = SiteScopedUserFactory::create($site);
    test()->actingAs($actor);

    Livewire::test(EditUser::class, ['record' => $target->getKey()])->assertForbidden();
});

it('keeps refusing a save once the actor loses the permission after the page loaded', function (): void {
    [$site] = siteScopedUsersForReplacement();
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user', 'update_user']);
    $target = SiteScopedUserFactory::create($site);
    test()->actingAs($actor);

    $page = Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->assertSeeHtml('data-host-edit-user')
        ->fillForm(['name' => 'Not Saved', 'email' => $target->email])
        ->assertHasNoFormErrors()
        ->assertSeeHtml('data-host-edit-user');

    PermissionTeamContext::run($site->getKey(), static fn (): mixed => $actor->revokePermissionTo('update_user'));
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    // Save is the first request after the revocation, against a snapshot the page accepted.
    $page->call('save')->assertForbidden();

    expect($target->fresh()?->name)->not->toBe('Not Saved');
});

it('keeps the page refusing a user the actor may not reach', function (): void {
    Gate::policy(User::class, UserPolicy::class);
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user', 'update_user']);
    $foreign = SiteScopedUserFactory::create(Site::factory()->createOne());
    test()->actingAs($actor);

    Livewire::test(EditUser::class, ['record' => $foreign->getKey()])->assertNotFound();
});

it('refuses a class that is not a Filament page', function (): void {
    resolve(ResourcePageViewRegistry::class)->replace(User::class, 'host-admin::host-edit-user');
})->throws(ResourcePageViewReplacementException::class, 'is not a Filament page');

it('refuses a page that chooses its own view, where the replacement would be ignored', function (): void {
    resolve(ResourcePageViewRegistry::class)->replace(SitemapPage::class, 'host-admin::host-edit-user');
})->throws(ResourcePageViewReplacementException::class, 'chooses its view in');

it('stops a page whose replacement view is missing instead of rendering the stock view', function (): void {
    test()->actingAsAdmin();
    CapellAdmin::replacePageView(EditUser::class, 'host-admin::missing-view');
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
})->throws(Exception::class, 'View [missing-view] not found');

it('still answers forbidden, not an error, when the replacement view is missing', function (): void {
    CapellAdmin::replacePageView(EditUser::class, 'host-admin::missing-view');
    [$site] = siteScopedUsersForReplacement();
    $actor = SiteScopedUserFactory::create($site, ['view_user', 'view_any_user']);
    $target = SiteScopedUserFactory::create($site);
    test()->actingAs($actor);

    Livewire::test(EditUser::class, ['record' => $target->getKey()])->assertForbidden();
});

it('replaces the view only in the panel it names', function (): void {
    test()->actingAsAdmin();
    $user = UserFactory::new()->createOne(['name' => 'Panel Scoped']);
    $panel = 'admin';
    Filament::setCurrentPanel($panel);

    resolve(ResourcePageViewRegistry::class)->forget(EditUser::class);
    CapellAdmin::replacePageView(EditUser::class, 'host-admin::host-edit-user', panel: 'another-panel');

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->assertDontSeeHtml('data-host-edit-user');

    CapellAdmin::replacePageView(EditUser::class, 'host-admin::host-edit-user', panel: $panel);

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->assertSeeHtml('data-host-edit-user');
});

it('matches a page registered with a leading backslash or different letter case', function (string $spelling): void {
    test()->actingAsAdmin();
    resolve(ResourcePageViewRegistry::class)->forget(EditUser::class);
    /** @var class-string $page PHP class names ignore case and a leading backslash. */
    $page = $spelling;
    CapellAdmin::replacePageView($page, 'host-admin::host-edit-user');
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->assertSeeHtml('data-host-edit-user');
})->with([
    'leading backslash' => '\\' . EditUser::class,
    'lower case' => strtolower(EditUser::class),
]);

it('keeps the replacement when the page sets its own view on mount and on update', function (): void {
    test()->actingAsAdmin();
    CapellAdmin::replacePageView(PageSettingItsViewOnMount::class, 'host-admin::host-simple-page');

    Livewire::test(PageSettingItsViewOnMount::class)
        ->assertSeeHtml('data-host-simple-page')
        ->call('refresh')
        ->assertSee('Host page, refreshed 1 times')
        // A lazy page's mount() runs as a call like this one, after hydration.
        ->call('chooseOwnView')
        ->assertSee('Host page, refreshed 2 times');

    resolve(ResourcePageViewRegistry::class)->forget(PageSettingItsViewOnMount::class);
});

it('refuses an empty panel name rather than replacing the view in every panel', function (): void {
    CapellAdmin::replacePageView(EditUser::class, 'host-admin::host-edit-user', panel: '');
})->throws(ResourcePageViewReplacementException::class, 'is empty');

it('refuses a page that renders a view of its own choosing', function (): void {
    CapellAdmin::replacePageView(PageRenderingItsOwnView::class, 'host-admin::host-edit-user');
})->throws(ResourcePageViewReplacementException::class, 'PageRenderingItsOwnView::render()');

/** @return array{0: Site} */
function siteScopedUsersForReplacement(): array
{
    Gate::policy(User::class, UserPolicy::class);
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    $site = Site::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->getKey());

    return [$site];
}
