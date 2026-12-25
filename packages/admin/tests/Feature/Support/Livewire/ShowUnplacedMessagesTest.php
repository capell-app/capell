<?php

declare(strict_types=1);

use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\SetupSiteLanguageAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Support\Livewire\ShowUnplacedMessages;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    SeedDefaultRolesAction::run();
    test()->actingAsAdmin();
    Filament::setCurrentPanel('admin');
});

it('says under the address that somebody already uses it, and what to do then', function (): void {
    Mail::fake();
    test()->createUser(['email' => 'here@example.test']);

    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->fillForm(['name' => 'Same Person', 'email' => 'Here@example.test', 'preset' => RolePreset::Editor->value])
        ->callMountedAction()
        ->assertHasActionErrors(['email' => [__('capell-admin::invitations.validation.email_taken')]])
        ->assertActionMounted('inviteUser')
        ->assertNotNotified();

    expect(__('capell-admin::invitations.validation.email_taken'))->toContain(__('capell-admin::site_permissions.give_access'));
    Mail::assertNothingSent();
});

it('shows a message as a notice when the box has no field of its name', function (): void {
    $site = Site::factory()->createOne();
    $language = Language::factory()->make(['code' => 'testlang']);
    SetupSiteLanguageAction::shouldRun()->andThrow(ValidationException::withMessages(['path' => 'That <address> is taken.']));

    Livewire::test(ManageLanguages::class)
        ->mountAction('create')
        ->fillForm([
            'name' => $language->name,
            'code' => $language->code,
            'locale' => $language->locale,
            'flag' => $language->flag,
            'order' => 1,
            'setup' => true,
            'setup_sites' => [$site->id],
        ])
        ->callMountedAction()
        ->assertHasErrors('path')
        ->assertNotified(
            Notification::make()
                ->title(__('capell-admin::message.action_refused'))
                ->body('That &lt;address&gt; is taken.')
                ->danger()
                ->persistent(),
        );
});

it('sends no notice outside a panel, where it would wait for another screen', function (): void {
    Filament::setCurrentPanel(null);
    $component = Livewire::test(ListUsers::class);

    ShowUnplacedMessages::handle($component->instance(), ValidationException::withMessages(['path' => 'Words for nobody.']));

    $component->assertNotNotified();
});

it('shows a message named after a setting of the page itself, or after nothing', function (): void {
    $component = Livewire::test(ListUsers::class);

    // Every page of the panel has a `title` of its own that nobody types into. The second line has no name.
    ShowUnplacedMessages::handle($component->instance(), ValidationException::withMessages(['title' => 'That title is taken.', 'No name.']));

    $component->assertNotified(
        Notification::make()
            ->title(__('capell-admin::message.action_refused'))
            ->body('That title is taken. No name.')
            ->danger()
            ->persistent(),
    );
});

it('leaves a message that already has its place alone', function (): void {
    Livewire::test(ListUsers::class)
        ->mountAction('inviteUser')
        ->fillForm(['name' => '', 'email' => 'not an address'])
        ->callMountedAction()
        ->assertHasActionErrors(['name' => 'required', 'email' => 'email'])
        ->assertNotNotified();
});
