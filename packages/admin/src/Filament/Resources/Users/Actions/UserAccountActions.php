<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Actions;

use Capell\Admin\Actions\Auth\IssueAdminLoginLinkAction;
use Capell\Admin\Actions\Auth\SendAddressConfirmationLinkAction;
use Capell\Admin\Actions\Users\EmailUserSignInLinkAction;
use Capell\Admin\Actions\Users\RequireUserPasswordResetAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Filament\Actions\Users\ImpersonateAction;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Support\Auth\AddressConfirmation;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Everything you can do to one person's account, in one menu. The Users list shows it on every row and
 * the person's own page shows it in the header, so the two never drift apart. Items that do not apply
 * are disabled with the reason, never removed, so the menu looks the same on every row.
 */
final class UserAccountActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make(self::actions())
            ->label(__('capell-admin::users_list.account_actions.menu'))
            ->icon(Heroicon::EllipsisVertical)
            ->color('gray')
            ->dropdownPlacement('bottom-end');
    }

    /**
     * @return array<int, Action>
     */
    public static function actions(): array
    {
        // Read once per render so a page of rows costs one role query, not one per row.
        $scopedRoleIds = null;

        return [
            ImpersonateAction::make()
                ->label(__('capell-admin::button.act_as_owner')),
            self::emailSignInLink(),
            self::copySignInLink(),
            self::requirePasswordReset(),
            self::resendInvitation(),
            self::sendConfirmationLink(),
            self::editRole(function () use (&$scopedRoleIds): array {
                return $scopedRoleIds ??= array_values(RoleResource::getEloquentQuery()->pluck('id')
                    ->filter(fn (mixed $id): bool => is_int($id) || is_string($id))
                    ->all());
            }),
        ];
    }

    public static function emailSignInLink(): Action
    {
        return Action::make('email-sign-in-link')
            ->label(__('capell-admin::users_list.account_actions.email_link.label'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->visible(fn (?Model $record): bool => UserAccountActionGuard::canManage(auth()->user(), $record))
            ->disabled(fn (?Model $record): bool => self::linkRefusal($record) !== null)
            ->tooltip(fn (?Model $record): ?string => self::linkRefusal($record))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::users_list.account_actions.email_link.heading'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::users_list.account_actions.email_link.description', [
                'email' => (string) $record?->getAttribute('email'),
                'minutes' => AdminLoginLinks::expiresInMinutes(),
            ]))
            ->modalSubmitActionLabel(__('capell-admin::users_list.account_actions.email_link.submit'))
            ->action(function (Model $record): void {
                $actor = auth()->user();
                abort_unless($actor instanceof Authenticatable && $record instanceof Authenticatable, 403);

                EmailUserSignInLinkAction::run($record, $actor);

                Notification::make()->title(__('capell-admin::users_list.account_actions.email_link.sent'))->success()->send();
            });
    }

    public static function copySignInLink(): Action
    {
        return Action::make('copy-sign-in-link')
            ->label(__('capell-admin::users_list.account_actions.copy_link.label'))
            ->icon(Heroicon::OutlinedLink)
            ->visible(fn (?Model $record): bool => UserAccountActionGuard::canHandOverLink(auth()->user(), $record))
            ->disabled(fn (?Model $record): bool => self::linkRefusal($record) !== null)
            ->tooltip(fn (?Model $record): ?string => self::linkRefusal($record))
            ->modalHeading(__('capell-admin::users_list.account_actions.copy_link.heading'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::users_list.account_actions.copy_link.description', [
                'name' => (string) $record?->getAttribute('name'),
                'minutes' => AdminLoginLinks::expiresInMinutes(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::users_list.account_actions.copy_link.close'))
            ->fillForm(function (Model $record): array {
                $actor = auth()->user();
                abort_unless($actor instanceof Authenticatable && $record instanceof Authenticatable && UserAccountActionGuard::canHandOverLink($actor, $record), 403);

                activity('support')
                    ->event('sign_in_link_copied')
                    ->causedBy($actor)
                    ->performedOn($record)
                    ->log((string) __('capell-admin::users_list.account_actions.copy_link.logged'));

                return ['link' => IssueAdminLoginLinkAction::run($record, AdminLoginLinks::panel())];
            })
            ->schema([
                TextInput::make('link')
                    ->label(__('capell-admin::users_list.account_actions.copy_link.field'))
                    ->readOnly()
                    ->copyable(copyMessage: (string) __('capell-admin::users_list.account_actions.copy_link.copied'))
                    ->dehydrated(false),
            ]);
    }

    public static function requirePasswordReset(): Action
    {
        return Action::make('require-password-reset')
            ->label(__('capell-admin::users_list.account_actions.reset_password.label'))
            ->icon(Heroicon::OutlinedKey)
            ->color('danger')
            ->visible(fn (?Model $record): bool => UserAccountActionGuard::canManage(auth()->user(), $record))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::users_list.account_actions.reset_password.heading'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::users_list.account_actions.reset_password.description', [
                'name' => (string) $record?->getAttribute('name'),
                'email' => (string) $record?->getAttribute('email'),
            ]))
            ->modalSubmitActionLabel(__('capell-admin::users_list.account_actions.reset_password.submit'))
            ->action(function (Model $record): void {
                $actor = auth()->user();
                abort_unless($actor instanceof Authenticatable && $record instanceof Authenticatable, 403);

                try {
                    RequireUserPasswordResetAction::run($record, $actor);
                } catch (Throwable $throwable) {
                    Notification::make()->title(__('capell-admin::users_list.account_actions.reset_password.failed'))->body(FailureReason::of($throwable)->toHtml())->danger()->send();

                    return;
                }

                Notification::make()->title(__('capell-admin::users_list.account_actions.reset_password.sent'))->success()->send();
            });
    }

    public static function resendInvitation(): Action
    {
        return Action::make('resend-invitation')
            ->label(__('capell-admin::invitations.resend.label'))
            ->icon('heroicon-o-envelope')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::invitations.resend.heading'))
            ->modalDescription(fn (?Model $record): string => __('capell-admin::invitations.resend.description', ['email' => (string) $record?->getAttribute('email')]))
            ->modalSubmitActionLabel(__('capell-admin::invitations.resend.submit'))
            ->visible(function (?Model $record): bool {
                $actor = auth()->user();

                return $record instanceof User && $actor instanceof User && ResendUserInvitationAction::canResend($record, $actor);
            })
            ->action(function (Model $record): void {
                $actor = auth()->user();

                abort_unless($actor instanceof Authenticatable && $record instanceof Authenticatable, 403);

                ResendUserInvitationAction::run($record, $actor);

                Notification::make()->title(__('capell-admin::invitations.resend.sent_title'))->success()->send();
            });
    }

    /** For a person whose address waits for confirmation, on their own account too. */
    public static function sendConfirmationLink(): Action
    {
        return Action::make('send-confirmation-link')
            ->label(__('capell-admin::address_confirmation.send.label'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->visible(fn (?Model $record): bool => AddressConfirmation::maySend(auth()->user(), $record))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::address_confirmation.send.heading'))
            ->modalDescription(fn (?Model $record): string => (string) __('capell-admin::address_confirmation.send.description', [
                'email' => (string) $record?->getAttribute('email'),
                'minutes' => AddressConfirmation::EXPIRES_IN_MINUTES,
            ]))
            ->modalSubmitActionLabel(__('capell-admin::address_confirmation.send.submit'))
            ->action(function (Model $record): void {
                $actor = auth()->user();
                abort_unless($actor instanceof Authenticatable && AddressConfirmation::maySend($actor, $record), 403);

                try {
                    $waitSeconds = SendAddressConfirmationLinkAction::run($record, $actor);
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-admin::address_confirmation.send.failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                if ($waitSeconds !== null) {
                    Notification::make()
                        ->title(trans_choice('capell-admin::address_confirmation.send.wait', (int) ceil($waitSeconds / 60)))
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()->title(__('capell-admin::address_confirmation.send.sent'))->success()->send();
            });
    }

    /** @param Closure(): list<int|string>|null $scopedIds */
    public static function editRole(?Closure $scopedIds = null): Action
    {
        return Action::make('edit-role')
            ->label(__('capell-admin::button.edit_role_permissions'))
            ->modalDescription(__('capell-admin::generic.shared_role_permissions_notice'))
            ->icon('heroicon-o-shield-check')
            ->visible(fn (Model $record): bool => self::editableRoles($record, $scopedIds instanceof Closure ? $scopedIds() : null) !== [])
            ->schema([
                Select::make('role_id')
                    ->label(__('capell-admin::table.role'))
                    ->options(fn (Model $record): array => self::editableRoleOptions($record))
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data, Model $record, Action $action): void {
                $role = collect(self::editableRoles($record))->firstWhere('id', (int) $data['role_id']);

                abort_unless($role instanceof Role, 403);

                $action->redirect(RoleResource::getUrl('edit', ['record' => $role]));
            });
    }

    private static function linkRefusal(?Model $record): ?string
    {
        return $record instanceof Authenticatable ? UserAccountActionGuard::signInLinkRefusal($record) : null;
    }

    /**
     * @param  list<int|string>|null  $scopedIds
     * @return list<Role>
     */
    private static function editableRoles(Model $record, ?array $scopedIds = null): array
    {
        $roles = $record->getRelationValue('roles');

        if (! $roles instanceof Collection) {
            return [];
        }

        // Options and submission recheck scope; only row visibility uses the snapshot.
        $scopedIds ??= RoleResource::getEloquentQuery()->whereKey($roles->modelKeys())->pluck('id')->all();

        return array_values(
            $roles
                ->filter(fn (mixed $role): bool => $role instanceof Role && in_array($role->getKey(), $scopedIds, true) && RoleResource::canEdit($role))
                ->all(),
        );
    }

    /** @return array<int, string> */
    private static function editableRoleOptions(Model $record): array
    {
        $teamKey = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return collect(self::editableRoles($record))
            ->mapWithKeys(fn (Role $role): array => [$role->getKey() => RoleLabel::label($role->name) . ' — ' . (
                $role->getAttribute($teamKey) === null
                    ? __('capell-admin::generic.role_scope_global')
                    : __('capell-admin::generic.role_scope_site', ['site' => $role->getAttribute($teamKey)])
            )])
            ->all();
    }
}
