<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

/** Signs in somebody holding exactly the permissions one of the default roles has. */
function signInForPageHealth(?RolePreset $role, Page $page): void
{
    if (! $role instanceof RolePreset) {
        test()->actingAsAdmin();

        return;
    }

    $permissions = resolve(RoleTemplatePermissions::class)->permissionsFor($role->template());
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $person = test()->createUserWithPermission($permissions);
    $person->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($person);
}

it('opens every diagnostic for somebody who may use the developer tools', function (?RolePreset $role): void {
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    signInForPageHealth($role, $page);

    if ($role instanceof RolePreset) {
        auth()->user()?->forceFill([DeveloperTools::COLUMN => true])->save();
    }

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->mountAction('frontendResourceDiagnostics')
        ->assertActionMounted('frontendResourceDiagnostics')
        ->assertMountedActionModalSee(__('capell-admin::generic.resource_graph'))
        ->unmountAction()
        ->mountAction('frontendSourceMap')
        ->assertActionMounted('frontendSourceMap');
})->with([
    'super admin' => [null],
    'author with the switch on' => [RolePreset::Author],
]);

it('opens no diagnostic for a role without the developer tools', function (RolePreset $role): void {
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    signInForPageHealth($role, $page);

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertActionHidden('frontendResourceDiagnostics')
        ->assertActionHidden('frontendSourceMap');
})->with([RolePreset::Author, RolePreset::Editor, RolePreset::Administrator]);

it('lists what a page loads and any problem with it', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    app()->instance('capell.frontend.page-resource-diagnostics', fn (Page $page): array => [
        'context' => ['page' => $page->name],
        'graph' => ['assets' => [[
            'handle' => 'gallery', 'package' => 'capell-app/gallery', 'source' => '/vendor/gallery.css', 'kind' => 'style', 'placement' => 'head', 'reasons' => [],
        ]]],
        'conflicts' => [['code' => 'external-integrity-missing', 'severity' => 'warning', 'handle' => 'broken-script', 'package' => 'capell-app/gallery', 'url' => 'https://cdn.test/broken.js']],
    ]);

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->mountAction('frontendResourceDiagnostics')
        ->assertMountedActionModalSee('/vendor/gallery.css')
        ->assertMountedActionModalSee('capell-app/gallery')
        ->assertMountedActionModalSee('broken-script');
});

it('says so when there is nothing to report on', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->subDay()]);
    app()->instance('capell.frontend.page-resource-diagnostics', fn (): array => []);

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->mountAction('frontendResourceDiagnostics')
        ->assertMountedActionModalSee(__('capell-admin::generic.resource_graph_empty'));
});

it('shows one grey Unpublished badge for a page that was taken down', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne([
        'visible_from' => now()->subMonth(),
        'visible_until' => now()->subDay(),
    ]);

    Livewire::withoutLazyLoading()->test(ListPages::class)
        ->assertTableColumnStateSet('publish_status', ['Unpublished'], $page);

    expect(resolve(PageTableStatusResolver::class)->resolve($page)->color)->toBe('gray');
});
