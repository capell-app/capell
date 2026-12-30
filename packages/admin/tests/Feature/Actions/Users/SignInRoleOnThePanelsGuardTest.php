<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Core\Actions\Install\CreateAdditionalInstallUsersAction;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

// An admin with a guard of its own, for the same people as the site. Shield 4.4 lets in by a role of that guard only.
beforeEach(function (): void {
    config()->set('auth.guards.staff', config('auth.guards.web'));
    FilamentPanels::get('admin')->authGuard('staff');
});

it('lets a person in whom an administrator chose, also when they hold the sign-in role of the site', function (bool $holdsSiteRole): void {
    $user = $this->createUser();

    if ($holdsSiteRole) {
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
    }

    expect(GrantPanelAccessAction::run($user, 'web'))->toBeTrue()
        ->and($user->fresh()?->canAccessPanel(FilamentPanels::get('admin')))->toBeTrue()
        ->and(GrantPanelAccessAction::run($user->fresh(), 'web'))->toBeFalse();
})->with(['nothing held' => [false], 'the role of the site held' => [true]]);

it('keeps out a person nobody chose', function (): void {
    expect($this->createUser()->canAccessPanel(FilamentPanels::get('admin')))->toBeFalse();
});

it('lets in the administrator that a command makes', function (): void {
    expect(Artisan::call('capell:user', ['email' => 'owner@example.test', '--create' => true]))->toBe(0);

    expect(User::query()->where('email', 'owner@example.test')->firstOrFail()->canAccessPanel(FilamentPanels::get('admin')))->toBeTrue();
});

it('lets in the people the installation makes', function (): void {
    CreateAdditionalInstallUsersAction::run([
        new NewUserData('Super Admin', 'super-admin@example.test', 'password123', 'super_admin'),
        new NewUserData('Editor', 'editor@example.test', 'password123', 'editor'),
    ], new NullProgressReporter);

    foreach (['super-admin@example.test', 'editor@example.test'] as $email) {
        expect(User::query()->where('email', $email)->firstOrFail()->canAccessPanel(FilamentPanels::get('admin')))->toBeTrue();
    }
});

it('opens the admin for the first administrator of a new installation, and changes nobody else', function (): void {
    $bystander = $this->createUser();
    $bystander->assignRole(Role::findOrCreate('panel_user', 'web'));

    $rolesBefore = $bystander->roles()->pluck('roles.id')->all();

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_RESOLVE_USER, new InstallRunState(new InstallInputData(
        siteUrl: 'https://example.com',
        packages: ['capell-app/admin'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        newUser: new NewUserData('Owner', 'owner@example.test', 'password123'),
    ), new NullProgressReporter));

    $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();

    expect($owner->canAccessPanel(FilamentPanels::get('admin')))->toBeTrue()
        ->and($bystander->roles()->pluck('roles.id')->all())->toBe($rolesBefore);

    $this->actingAs($owner, 'staff')->get((string) FilamentPanels::get('admin')->getUrl())->assertOk();
});
