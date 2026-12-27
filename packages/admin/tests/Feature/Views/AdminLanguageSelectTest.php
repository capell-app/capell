<?php

declare(strict_types=1);

use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Language;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

use Spatie\Permission\Models\Role;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

it('renders the admin language select in the user menu when two admin locales are available', function (): void {
    /** @var view-string $view */
    $view = 'capell-admin::components.user-menu.admin-language-select';
    $language = Language::factory()->english()->create(['status' => true]);
    Language::factory()->forCountry('Deutsch', 'de_DE', 'de', 'de', order: 2)->create(['status' => true]);
    $user = UserFactory::new()->createOne(['preferred_admin_language_id' => $language->getKey()]);

    actingAs($user);

    $html = view($view)->render();

    expect($html)
        ->toContain('capell-admin-user-menu-language')
        ->toContain('data-capell-admin-language-select-panel="true"')
        ->toContain(route('capell-admin.profile.language.update'))
        ->toContain('Deutsch');

    $dom = domXPath($html);

    expect(domCount($dom, '//select/option[@selected]'))->toBe(1)
        ->and(trim(domText(domElement($dom, '//select/option[@selected]'))))->toBe('English');
});

it('hides the admin language select when only one admin locale is available', function (): void {
    /** @var view-string $view */
    $view = 'capell-admin::components.user-menu.admin-language-select';
    config()->set('app.locale', 'en');
    Language::factory()->english()->create(['status' => true]);
    // Enabled for the site, but the admin has no Welsh translations to switch to.
    Language::factory()->forCountry('Cymraeg', 'cy_GB', 'cy', 'gb-wls', order: 2)->create(['status' => true]);
    actingAs(UserFactory::new()->createOne());

    $html = view($view)->render();

    expect($html)
        ->not->toContain('capell-admin-user-menu-language')
        ->not->toContain('data-capell-admin-language-select-panel');
});

it('does not render the admin language select when there are no enabled languages', function (): void {
    /** @var view-string $view */
    $view = 'capell-admin::components.user-menu.admin-language-select';
    Language::factory()->english()->create(['status' => false]);
    actingAs(UserFactory::new()->createOne());

    $html = view($view)->render();

    expect($html)->not->toContain('capell-admin-user-menu-language');
});

it('does not render the admin language select on Filament auth routes', function (): void {
    /** @var view-string $view */
    $view = 'capell-admin::components.user-menu.admin-language-select';
    Language::factory()->english()->create(['status' => true]);
    // Filament serves this route to signed-in panel users, and the panel runtime holds it to that.
    Role::findOrCreate('panel_user', 'web');
    test()->actingAsRole('panel_user');

    // Registered in the panel's route group, as Filament registers it.
    Route::name('filament.admin.')->group(static function () use ($view): void {
        Route::get('/admin/multi-factor-authentication/set-up', fn (): Factory|View => view($view))
            ->name('auth.multi-factor-authentication.set-up-required');
    });
    Route::getRoutes()->refreshNameLookups();

    get(route('filament.admin.auth.multi-factor-authentication.set-up-required'))
        ->assertOk()
        ->assertDontSee('capell-admin-user-menu-language');
});

it('does not render the admin language select before the user preference column exists', function (): void {
    /** @var view-string $view */
    $view = 'capell-admin::components.user-menu.admin-language-select';
    Language::factory()->english()->create(['status' => true]);
    actingAs(UserFactory::new()->createOne());

    Schema::shouldReceive('hasTable')
        ->with('users')
        ->andReturnTrue();
    Schema::shouldReceive('hasColumn')
        ->with('users', 'preferred_admin_language_id')
        ->andReturnFalse();

    $html = view($view)->render();

    expect($html)->not->toContain('capell-admin-user-menu-language');
});
