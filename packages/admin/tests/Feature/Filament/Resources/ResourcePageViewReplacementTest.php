<?php

declare(strict_types=1);

use Capell\Admin\Exceptions\ResourcePageViewReplacementException;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\SitemapPage;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Support\SiteScopedUserFactory;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Policies\UserPolicy;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\View\ViewException;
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

it('names the missing view instead of rendering the page without it', function (): void {
    test()->actingAsAdmin();
    resolve(ResourcePageViewRegistry::class)->replace(EditUser::class, 'host-admin::missing-view');
    $user = UserFactory::new()->createOne();

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
})->throws(ViewException::class, 'The view [host-admin::missing-view] registered to replace the view of');
