<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Auth;

use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SimplePage;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Override;

/**
 * Where someone who signed in with a temporary password, such as the one Capell Cloud generates for a
 * new site's admin, chooses their own before using the admin.
 *
 * @property-read Schema $form
 */
class ChangeTemporaryPassword extends SimplePage
{
    public const string ROUTE_NAME = 'auth.temporary-password.change';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function registerRoute(Panel $panel): void
    {
        Route::get('/change-password', static::class)->name(self::ROUTE_NAME);
    }

    public static function url(Panel $panel): string
    {
        return route($panel->generateRouteName(self::ROUTE_NAME));
    }

    public function mount(): void
    {
        $user = $this->user();

        if (! $user instanceof Model || ! resolve(TemporaryAdminPassword::class)->requiresCoreChange($user)) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->form->fill();
    }

    public function save(): void
    {
        $user = $this->user();
        $temporaryAdminPassword = resolve(TemporaryAdminPassword::class);

        if (! $user instanceof Model || ! $temporaryAdminPassword->requiresCoreChange($user)) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $password = (string) $this->form->getState()['password'];

        $currentHash = $user->getAttribute('password');

        if (is_string($currentHash) && Hash::check($password, $currentHash)) {
            throw ValidationException::withMessages([
                'data.password' => __('capell-admin::temporary_password.same_as_temporary'),
            ]);
        }

        $temporaryAdminPassword->changePassword($user, $password);

        // The password hash changed, so keep this session signed in under the new one.
        $authenticatable = Filament::auth()->user();
        if ($authenticatable !== null) {
            Filament::auth()->login($authenticatable);
        }

        session()->regenerate();

        $this->redirect(Filament::getUrl());
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::temporary_password.title');
    }

    #[Override]
    public function getHeading(): string|Htmlable|null
    {
        return __('capell-admin::temporary_password.heading');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::temporary_password.subheading');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                TextInput::make('password')
                    ->label(__('capell-admin::temporary_password.password'))
                    ->helperText(__('capell-admin::temporary_password.password_help'))
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->rule(PasswordRule::default())
                    ->same('passwordConfirmation')
                    ->autocomplete('new-password'),
                TextInput::make('passwordConfirmation')
                    ->label(__('capell-admin::temporary_password.password_confirmation'))
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->dehydrated(false)
                    ->autocomplete('new-password'),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('capell-admin::temporary_password.submit'))
                            ->submit('save'),
                    ])->fullWidth(),
                ]),
        ]);
    }

    private function user(): ?Model
    {
        $user = Filament::auth()->user();

        return $user instanceof Model ? $user : null;
    }
}
