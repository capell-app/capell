<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Data\SitePermissions\SiteAccessGivenData;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Admin\Support\Users\UserListState;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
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

    /**
     * Said first on the page of someone who holds a role but would sign in to no pages,
     * with this action as the one thing that puts it right.
     */
    public static function noSiteCallout(Model $person): Callout
    {
        return Callout::make(__('capell-admin::users_list.no_site_yet'))
            ->key('noSiteYet')
            ->description(__('capell-admin::site_permissions.no_site_yet_description', ['name' => (string) $person->getAttribute('name')]))
            ->warning()
            ->columnSpanFull()
            ->visible(fn (): bool => UserListState::cannotOpenAnySite($person))
            ->actions([self::make($person)->record($person)->color('primary')->button()]);
    }

    public static function make(?Model $person = null): Action
    {
        return Action::make(self::NAME)
            ->label(__('capell-admin::site_permissions.give_access'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->modalHeading(__('capell-admin::site_permissions.give_access'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::site_permissions.give_access_description', ['name' => (string) $record?->getAttribute('name')]))
            ->visible(fn (?Model $record): bool => $record instanceof User && SiteAccessFields::mayGiveTo($record) && SiteAccessFields::siteOptions() !== [])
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
                    $given = GrantUserSiteAccessAction::run($actor, $record, $grants);
                } catch (AuthorizationException|ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title((string) __('capell-admin::site_permissions.access_refused'))
                        ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : (string) __('capell-admin::site_permissions.user_not_available'))
                        ->send();

                    return;
                }

                self::sayWhatHappened($given, (string) $record->getAttribute('name'));
            });
    }

    private static function sayWhatHappened(SiteAccessGivenData $given, string $name): void
    {
        $message = Notification::make();

        match (true) {
            $given->rolesAdded => $message->success()
                ->title((string) __('capell-admin::site_permissions.access_given'))
                ->body($given->signInGiven ? (string) __('capell-admin::site_permissions.sign_in_given', ['name' => $name]) : null),
            $given->signInGiven => $message->success()
                ->title((string) __('capell-admin::site_permissions.sign_in_given', ['name' => $name]))
                ->body((string) __('capell-admin::site_permissions.roles_held_already', ['name' => $name])),
            default => $message->info()
                ->title((string) __('capell-admin::site_permissions.nothing_given'))
                ->body((string) __('capell-admin::site_permissions.roles_held_already', ['name' => $name])),
        };

        $message->send();
    }
}
