<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Pages\AdminProblemPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\ErrorHandler\Error\FatalError;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    // The page names up to two administrators, so a person whom an earlier test left in the
    // database would be named beside the one a test here makes.
    DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))->delete();
});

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
        ->assertSee(__('capell-admin::problem.denied_message', ['role' => RolePreset::Editor->label()]))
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

it('brings the scripts without which nobody sees the page', function (): void {
    // Bug caught: the words were in the page, but the admin's layout stays invisible until its scripts run.
    test()->actingAsAdmin();

    $html = (string) test()->get(PageResource::getUrl('edit', ['record' => 999_999]))->assertNotFound()->getContent();

    expect(preg_match_all('~<script[^>]+src="[^"]*livewire[^"]*\.js~', $html))->toBe(1);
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

it('gives someone without admin access the stock page, with no sidebar or administrator names', function (): void {
    test()->createUserWithRole('super_admin', ['name' => 'Ada Admin']);
    Role::findOrCreate('member', 'web')->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'));
    test()->actingAs(test()->createUserWithRole('member', ['name' => 'Mona Member']));

    foreach (['/admin', UserResource::getUrl('index')] as $url) {
        test()->get($url)
            ->assertForbidden()
            ->assertDontSee('data-admin-problem', escape: false)
            ->assertDontSee('fi-sidebar', escape: false)
            ->assertDontSee('Ada Admin');
    }
});

it('leaves an embedded install with the host error pages, naming none of its accounts', function (): void {
    test()->createUserWithRole('super_admin', ['name' => 'Ada Admin']);
    actingAsPagesOnlyEditor();
    config(['capell.install.mode' => 'embedded']);

    try {
        test()->get(UserResource::getUrl('index'))
            ->assertForbidden()
            ->assertDontSee('data-admin-problem', escape: false)
            ->assertDontSee('Ada Admin');
    } finally {
        config(['capell.install.mode' => 'standalone']);
    }
});

it('leaves Livewire requests to the stock error response', function (): void {
    actingAsPagesOnlyEditor();

    test()->get(UserResource::getUrl('index'), ['X-Livewire' => 'true'])
        ->assertForbidden()
        ->assertDontSee('data-admin-problem', escape: false);
});

it('names the administrator role the install configures', function (): void {
    config(['capell.roles.administrator' => 'site_manager']);
    Role::findOrCreate('site_manager', 'web');
    test()->createUserWithRole('site_manager', ['name' => 'Sam Manager']);
    actingAsPagesOnlyEditor();

    test()->get(UserResource::getUrl('index'))
        ->assertForbidden()
        ->assertSee(__('capell-admin::problem.ask_one', ['name' => 'Sam Manager']));
});

it('names no one the person could not see in the Users list when sites are kept apart', function (): void {
    config(['permission.teams' => true]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = true;
    $registrar->forgetCachedPermissions();

    try {
        $site = Site::factory()->createOne();
        $registrar->setPermissionsTeamId(null);
        test()->createUserWithRole('super_admin', ['name' => 'Sue Global']);

        $registrar->setPermissionsTeamId($site->getKey());
        $editor = test()->createUserWithRole(Role::findOrCreate('editor', 'web')->name, ['name' => 'Eddie Editor']);
        $registrar->setPermissionsTeamId(null);
        test()->actingAs($editor);

        $page = new AdminProblemPage;
        $page->status = 403;

        // Sue holds no role on a site Eddie works on, so the Users list would not show her to him.
        expect($page->getWhoToAsk())->toBe(__('capell-admin::problem.ask_an_administrator'));
    } finally {
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});

it('keeps the sidebar when a screen breaks, and shows none of the fault', function (): void {
    config(['app.debug' => false]);
    test()->actingAsAdmin();
    Event::listen('composing: capell-admin::filament.pages.site-health', static fn () => throw new RuntimeException('secret table name'));

    test()->get(SiteHealthPage::getUrl())
        ->assertInternalServerError()
        ->assertSee('data-admin-problem="500"', escape: false)
        ->assertSee('fi-sidebar', escape: false)
        ->assertSee(__('capell-admin::problem.back_to_dashboard'))
        ->assertDontSee('secret table name');
});

it('leaves the sign-in and a developer with debug on their own answers', function (): void {
    config(['app.debug' => false]);
    test()->get(PageResource::getUrl('index'))->assertRedirect();

    config(['app.debug' => true]);
    test()->actingAsAdmin();
    Event::listen('composing: capell-admin::filament.pages.site-health', static fn () => throw new RuntimeException('for the developer'));

    test()->get(SiteHealthPage::getUrl())
        ->assertInternalServerError()
        ->assertDontSee(__('capell-admin::problem.broken_title'));
});

it('leaves a screen that ran out of memory to the plain error page', function (): void {
    config(['app.debug' => false]);
    test()->actingAsAdmin();
    Event::listen('composing: capell-admin::filament.pages.site-health', static fn () => throw new FatalError('Allowed memory size exhausted', 0, ['type' => E_ERROR, 'file' => __FILE__, 'line' => __LINE__]));

    test()->get(SiteHealthPage::getUrl())
        ->assertInternalServerError()
        ->assertDontSee('data-admin-problem', escape: false);
});
