<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Capell\Admin\Filament\Resources\PageUrls\Pages\ManagePageUrls;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Actions\Redirects\ValidateRedirectAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('redirect');

beforeEach(function (): void {
    config(['permission.teams' => true, 'auth.providers.users.model' => RealSiteScopedAdminResourceUser::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->language = $this->site->siteDomains->first()->language;
    $this->redirect = PageUrl::factory()->manualRedirect()->site($this->site)->language($this->language)
        ->createOne(['url' => '/old', 'target_url' => '/new']);
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

function signInForRedirects(RolePreset $preset): void
{
    $person = new RealSiteScopedAdminResourceUser;
    $person->forceFill(['name' => 'Sam', 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();
    $person->assignRoleForSite(test()->site, Role::query()->where('name', $preset->roleName())->firstOrFail());
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->actingAs($person->refresh());
}

it('lets only an administrator add, change or import redirects', function (RolePreset $preset, bool $allowed): void {
    signInForRedirects($preset);

    expect(RedirectResource::canCreate())->toBe($allowed)
        ->and(Gate::allows('createRedirect', PageUrl::class))->toBe($allowed)
        ->and(Gate::allows('update', $this->redirect))->toBe($allowed)
        ->and(Gate::allows('delete', $this->redirect))->toBe($allowed)
        ->and(SuggestedRedirectsTable::canUse())->toBe($allowed);

    $list = Livewire::test(ManageRedirects::class);

    if ($allowed) {
        $list->assertActionVisible('create')
            ->callAction(TestAction::make('edit')->table($this->redirect), data: ['target_url' => '/newer'])
            ->assertHasNoFormErrors();
        expect($this->redirect->refresh()->target_url)->toBe('/newer');

        return;
    }

    $list->assertActionHidden('create')->assertActionHidden(TestAction::make('edit')->table($this->redirect));
    expect($this->redirect->refresh()->target_url)->toBe('/new');
})->with([
    'author' => [RolePreset::Author, false],
    'editor' => [RolePreset::Editor, false],
    'administrator' => [RolePreset::Administrator, true],
]);

it('refuses a redirect sent through the page address form by somebody who only manages page addresses', function (): void {
    $page = Page::factory()->site($this->site)->withTranslations($this->language)->createOne();
    signInForRedirects(RolePreset::Editor);

    Livewire::test(ManagePageUrls::class)
        ->callAction('create', data: [
            'site_id' => $this->site->getKey(),
            'language_id' => $this->language->getKey(),
            'pageable_type' => $page->getMorphClass(),
            'pageable_id' => $page->getKey(),
            'type' => 'redirect',
            'url' => 'https://elsewhere.example/landing',
            'status' => true,
        ])
        ->assertHasFormErrors(['type']);

    expect(PageUrl::query()->where('type', UrlTypeEnum::Redirect)->count())->toBe(1);
});

it('refuses a redirect address with a space and says how to write one', function (string $address): void {
    signInForRedirects(RolePreset::Administrator);

    Livewire::test(ManageRedirects::class)
        ->callAction('create', data: [
            'site_id' => $this->site->getKey(),
            'language_id' => $this->language->getKey(),
            'url' => $address,
            'target_url' => '/new',
        ])
        ->assertHasFormErrors(['url']);

    expect(PageUrl::query()->where('url', $address)->exists())->toBeFalse()
        ->and(ValidateRedirectAction::run($address, '/new', (int) $this->site->getKey(), (int) $this->language->getKey())['errors'])
        ->toContain('The source URL cannot contain a space. Type %20 where the space goes.');
})->with(['in the middle' => '/summer fair', 'at the end' => '/summer-fair ', 'a no-break space' => "/summer\u{00A0}fair"]);

it('accepts a space written as %20', function (): void {
    expect(ValidateRedirectAction::run('/summer%20fair', '/new', (int) $this->site->getKey(), (int) $this->language->getKey())['errors'])->toBe([]);
});
