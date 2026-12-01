<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\SiteAccessFields;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Validation\ValidationException;

/** Gives the person being edited roles on chosen sites, without leaving the user. */
final class GiveSiteAccessAction
{
    public const string NAME = 'giveSiteAccess';

    public static function make(?Model $person = null): Action
    {
        return Action::make(self::NAME)
            ->label(__('capell-admin::site_permissions.give_access'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->modalHeading(__('capell-admin::site_permissions.give_access'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::site_permissions.give_access_description', ['name' => (string) $record?->getAttribute('name')]))
            ->visible(fn (?Model $record): bool => $record instanceof User && SiteAccessFields::siteOptions() !== [])
            ->schema([
                SiteAccessFields::repeater()
                    ->dehydrated()
                    ->minItems(1)
                    ->defaultItems(1),
                Text::make(fn (): string => (string) ($person instanceof Model ? AccountWideRoles::notice(AccountWideRoles::namesForUser($person)) : ''))
                    ->key('accountWideNotice')
                    ->color('warning')
                    ->visible(fn (): bool => $person instanceof Model && AccountWideRoles::namesForUser($person) !== []),
            ])
            ->action(function (array $data, ?Model $record): void {
                $actor = auth()->user();

                if (! $actor instanceof User || ! $record instanceof User) {
                    return;
                }

                try {
                    /** @var array<int, array{site_id: int|string, role_ids: array<int, int|string>}> $grants */
                    $grants = array_values((array) ($data['site_access'] ?? []));
                    GrantUserSiteAccessAction::run($actor, $record, $grants);
                } catch (AuthorizationException|ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title((string) __('capell-admin::site_permissions.access_refused'))
                        ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : (string) __('capell-admin::site_permissions.user_not_available'))
                        ->send();

                    return;
                }

                Notification::make()->success()->title((string) __('capell-admin::site_permissions.access_given'))->send();
            });
    }
}
