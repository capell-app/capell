<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Pages\Auth\ChangeTemporaryPassword;
use Capell\Admin\Http\Middleware\RequireTemporaryPasswordChange;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('filament-shield.panel_user.enabled', true);
    AssignPermissionsToRole::run(resources: ResourceEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
});

function temporaryPasswordAdmin(bool $mustChange): User
{
    $user = test()->createUserWithRole('super_admin', ['email' => 'owner@example.test', 'password' => Hash::make('temporary-password-123')]);
    $user->forceFill(['must_change_password' => $mustChange])->save();

    return $user->refresh();
}

function adminDashboardUrl(): string
{
    return FilamentPanels::get('admin')->getUrl() ?? throw new LogicException('The admin panel has no URL.');
}

function changeTemporaryPasswordUrl(): string
{
    return ChangeTemporaryPassword::url(FilamentPanels::get('admin'));
}

it('sends an admin with a temporary password to the change-password page instead of the dashboard', function (): void {
    $this->actingAs(temporaryPasswordAdmin(mustChange: true));

    $this->get(adminDashboardUrl())
        ->assertRedirect(changeTemporaryPasswordUrl());

    $this->get(changeTemporaryPasswordUrl())
        ->assertOk()
        ->assertSee(__('capell-admin::temporary_password.heading'));
});

it('lets the admin reach the dashboard once they have chosen their own password', function (): void {
    $admin = temporaryPasswordAdmin(mustChange: true);
    $this->actingAs($admin);

    Livewire::test(ChangeTemporaryPassword::class)
        ->fillForm(['password' => 'my-own-long-password-456', 'passwordConfirmation' => 'my-own-long-password-456'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertRedirect(Filament::getUrl());

    $admin->refresh();

    expect((bool) $admin->must_change_password)->toBeFalse()
        ->and(Hash::check('my-own-long-password-456', (string) $admin->password))->toBeTrue();

    $this->actingAs($admin)
        ->get(adminDashboardUrl())
        ->assertOk();
});

it('refuses the temporary password as the new password', function (): void {
    $admin = temporaryPasswordAdmin(mustChange: true);
    $this->actingAs($admin);

    Livewire::test(ChangeTemporaryPassword::class)
        ->fillForm(['password' => 'temporary-password-123', 'passwordConfirmation' => 'temporary-password-123'])
        ->call('save')
        ->assertHasFormErrors(['password']);

    expect((bool) $admin->refresh()->must_change_password)->toBeTrue();
});

it('leaves an admin without a temporary password on the dashboard', function (): void {
    $this->actingAs(temporaryPasswordAdmin(mustChange: false))
        ->get(adminDashboardUrl())
        ->assertOk();
});

it('holds back Livewire update requests from an admin with a temporary password', function (): void {
    // Persistent panel middleware is replayed on every Livewire update, so a page rendered earlier cannot be used.
    expect(Livewire::getPersistentMiddleware())->toContain(RequireTemporaryPasswordChange::class);
});
