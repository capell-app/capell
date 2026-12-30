<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Auth;

use Capell\Admin\Actions\Auth\ConfirmAddressAction;
use Capell\Admin\Http\Middleware\RequireUnalteredLink;
use Capell\Admin\Http\Middleware\SendNoReferrer;
use Capell\Admin\Support\Auth\AddressConfirmation;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Filament\Actions\Action;
use Filament\Pages\SimplePage;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Locked;
use Override;

/**
 * Where an emailed confirmation link lands. Opening it only checks the link; the person confirms by pressing the
 * button, so a mail program that opens links in advance confirms nothing.
 */
class ConfirmAddress extends SimplePage
{
    public const string ROUTE_NAME = 'auth.confirm-address';

    #[Locked]
    public string $user = '';

    #[Locked]
    public string $token = '';

    /** ready, done or invalid */
    #[Locked]
    public string $state = 'invalid';

    public static function registerRoute(Panel $panel): void
    {
        Route::get('/confirm-address', static::class)
            ->middleware([RequireUnalteredLink::class, SendNoReferrer::class])
            ->name(self::ROUTE_NAME);
    }

    public function mount(): void
    {
        $this->user = request()->string('user')->toString();
        $this->token = request()->string('token')->toString();
        $this->state = ConfirmAddressAction::run($this->user, $this->token, confirm: false) ? 'ready' : 'invalid';
    }

    public function confirm(): void
    {
        $this->state = ConfirmAddressAction::run($this->user, $this->token) ? 'done' : 'invalid';
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return (string) __('capell-admin::address_confirmation.page.title');
    }

    #[Override]
    public function getHeading(): string|Htmlable|null
    {
        return (string) match ($this->state) {
            'ready' => __('capell-admin::address_confirmation.page.ready.heading'),
            'done' => __('capell-admin::address_confirmation.page.done.heading'),
            default => __('capell-admin::address_confirmation.page.invalid.heading'),
        };
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return (string) match ($this->state) {
            'ready' => __('capell-admin::address_confirmation.page.ready.body'),
            'done' => __('capell-admin::address_confirmation.page.done.body'),
            default => __('capell-admin::address_confirmation.page.invalid.body', ['minutes' => AddressConfirmation::EXPIRES_IN_MINUTES]),
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Actions::make([
                $this->state === 'ready'
                    ? Action::make('confirm')
                        ->label(__('capell-admin::address_confirmation.page.submit'))
                        ->action('confirm')
                    : Action::make('backToAdmin')
                        ->label(__('capell-admin::address_confirmation.page.back'))
                        ->link()
                        ->url(AdminLoginLinks::panel()->getUrl()),
            ])->fullWidth(),
        ]);
    }
}
