<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Pages\Auth\SignInWithLink;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    // A real sign-in request runs through the panel's middleware, which sets the current panel.
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    config()->set('filament-shield.panel_user.enabled', true);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
    app()->instance(Timebox::class, new class extends Timebox
    {
        public function call(callable $callback, int $microseconds): mixed
        {
            return $callback($this);
        }
    });
});

function firstSignInAdmin(): User
{
    return test()->createUserWithRole('super_admin', ['email' => 'owner@example.test', 'password' => Hash::make('a-long-password')]);
}

function firstSignInHome(): Page
{
    $site = Site::factory()->createOne();
    SiteDomain::query()->where('site_id', $site->id)->forceDelete();
    SiteDomain::factory()->site($site)->default()->createOne();

    return Page::factory()->home()->site($site)->createOne(['visible_from' => PublishSentinel::draftValue()]);
}

/** Signs in through the link `capell:install` prints and returns where the browser is sent. */
function signInThroughInstallLink(): string
{
    expect(Artisan::call('capell:user', ['email' => 'owner@example.test']))->toBe(0);
    preg_match('/https?:\/\/\S+/', Artisan::output(), $matches);
    parse_str((string) parse_url($matches[0] ?? '', PHP_URL_QUERY), $query);

    $component = Livewire::withQueryParams($query)->test(SignInWithLink::class)->call('signIn');

    return (string) $component->effects['redirect'];
}

it('opens the homepage editor on the first sign-in after install', function (): void {
    firstSignInAdmin();
    $home = firstSignInHome();

    expect(signInThroughInstallLink())->toBe(GetEditPageResourceUrlAction::run($home));
});

it('opens guided setup while the site is waiting for it, then the homepage editor', function (): void {
    config()->set('capell-admin.dashboard.guided_setup.redirect', true);
    firstSignInAdmin();
    $home = firstSignInHome();
    $site = $home->site ?? throw new LogicException('The home page has no site.');
    $site->forceFill(['meta' => [...($site->meta ?? []), 'guided_setup' => ['fresh_install_at' => now()->toIso8601String()]]])->save();

    expect(signInThroughInstallLink())->toBe(GuidedSetup::getUrl());

    $site->forceFill(['meta' => [...($site->meta ?? []), 'guided_setup' => ['fresh_install_at' => now()->toIso8601String(), 'skipped_at' => now()->toIso8601String()]]])->save();
    app()->forgetScopedInstances();
    Auth::guard('web')->logout();
    session()->flush();

    expect(signInThroughInstallLink())->toBe(GetEditPageResourceUrlAction::run($home));
});

it('opens the dashboard once someone has edited the home page', function (): void {
    $user = firstSignInAdmin();
    $home = firstSignInHome();
    PageRevision::query()->create([
        'page_uuid' => $home->uuid,
        'version' => 1,
        'actor_id' => $user->getKey(),
        'summary' => 'Edited',
        'is_rollback' => false,
        'source' => 'edit',
        'occurred_at' => now(),
    ]);

    expect(signInThroughInstallLink())->toBe(FilamentPanels::get('admin')->getUrl());
});

it('keeps a page the person was already heading to', function (): void {
    firstSignInAdmin();
    firstSignInHome();
    session()->put('url.intended', 'http://localhost/admin/media');

    expect(signInThroughInstallLink())->toBe('http://localhost/admin/media');
});

it('opens the homepage editor after a password sign-in that started with a signed-out visit to the admin', function (): void {
    firstSignInAdmin();
    $home = firstSignInHome();
    $admin = FilamentPanels::get('admin');
    $adminUrl = $admin->getUrl() ?? throw new LogicException('The admin panel has no URL.');

    // A signed-out visit to the admin is sent to sign in and leaves the admin home as the intended URL.
    $this->get($adminUrl)->assertRedirect($admin->getLoginUrl());
    expect(session('url.intended'))->toBe($adminUrl);

    Livewire::test(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'a-long-password'])
        ->call('authenticate')
        ->assertRedirect(GetEditPageResourceUrlAction::run($home));
});

it('leaves a sign-in to another panel alone', function (): void {
    $user = firstSignInAdmin();
    firstSignInHome();
    Filament::setCurrentPanel(Panel::make()->id('portal')->authGuard('web'));

    Auth::guard('web')->login($user);

    expect(session()->has('url.intended'))->toBeFalse();
});
