<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Tables;

use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Actions\Users\SendTwoFactorRemindersAction;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Bridges\UserResourceBridgeResolver;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Support\Users\UserListState;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Override;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Actions\Impersonate;

class UsersTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        // Keep the rendering snapshot on this table, never across requests.
        $scopedRoleIds = null;
        // Hosts may keep their own users table without Laravel's email_verified_at column.
        $hasEmailVerifiedAt = self::usersTableHasColumn($table, 'email_verified_at');
        // Bio is a Capell column; a host's own users table may not have it, and searching it would fail.
        $hasBio = self::usersTableHasColumn($table, 'bio');
        $userModel = self::userModel($table);
        $tracksTwoFactor = $userModel instanceof Model && UserListState::tracksTwoFactor($userModel);
        $tracksLastSignIn = $userModel instanceof Model && UserListState::tracksLastSignIn($userModel);
        // Read once per render so the status column costs two queries, not two per row.
        $pendingEmails = null;
        $adminAccessIds = false;

        return ListKit::collapsibleFilters($table)
            ->columns([
                ImageColumn::make('avatar')
                    ->label(__('capell-admin::users_list.columns.avatar'))
                    ->state(fn (Model $record): string => Filament::getUserAvatarUrl($record))
                    ->circular()
                    ->imageSize(32)
                    ->width(0),
                NameColumn::make('name'),
                TextColumn::make('roles.name')
                    ->label(__('capell-admin::table.role'))
                    ->formatStateUsing(fn (string $state): string => RoleLabel::label($state))
                    ->badge()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('email')
                    ->label(__('capell-admin::table.email'))
                    ->sortable()
                    ->searchable()
                    ->url(fn (string $state): string => 'mailto:' . $state)
                    ->toggleable(),
                TextColumn::make('account_status')
                    ->label(__('capell-admin::users_list.columns.status'))
                    ->state(function (Model $record) use (&$pendingEmails, &$adminAccessIds): string {
                        $pendingEmails ??= UserListState::pendingInvitationEmails();

                        if ($adminAccessIds === false) {
                            $adminAccessIds = UserListState::adminAccessUserIds($record);
                        }

                        return UserListState::statusFor($record, $pendingEmails, $adminAccessIds)->value;
                    })
                    ->formatStateUsing(fn (string $state): string => UserAccountStatus::from($state)->label())
                    ->color(fn (string $state): string => UserAccountStatus::from($state)->color())
                    ->badge()
                    ->toggleable(),
                ...($tracksTwoFactor ? [
                    IconColumn::make('two_factor')
                        ->label(__('capell-admin::users_list.columns.two_factor'))
                        ->state(fn (Model $record): bool => UserListState::hasTwoFactor($record))
                        ->boolean()
                        ->tooltip(fn (bool $state): string => $state
                            ? __('capell-admin::users_list.two_factor_on')
                            : __('capell-admin::users_list.two_factor_off'))
                        ->alignCenter()
                        ->toggleable(),
                ] : []),
                ...($tracksLastSignIn ? [
                    TextColumn::make(UserListState::LAST_SIGNED_IN_COLUMN)
                        ->label(__('capell-admin::users_list.columns.last_signed_in'))
                        ->since()
                        ->dateTimeTooltip()
                        ->placeholder(__('capell-admin::users_list.never_signed_in'))
                        ->sortable()
                        ->toggleable(),
                ] : []),
                ...($hasBio ? [
                    TextColumn::make('bio')
                        ->label(__('capell-admin::table.biography'))
                        ->searchable()
                        ->limit()
                        ->formatStateUsing(static fn (?string $state): string => strip_tags((string) $state))
                        ->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                ...($hasEmailVerifiedAt ? [
                    DateColumn::make('email_verified_at')
                        ->label(__('capell-admin::table.email_verified_at'))
                        ->sortable()
                        ->searchable()
                        ->size('sm')
                        ->alignRight()
                        ->width(0)
                        ->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                DateColumn::make('created_at'),
                DateColumn::make('updated_at'),
                ...self::extenderColumns(),
            ])
            ->filters([
                SelectFilter::make('roles')
                    ->relationship('roles', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->orderBy('name'))
                    ->getOptionLabelFromRecordUsing(fn (Role $record): string => RoleLabel::label($record->name))
                    ->label(__('capell-admin::table.role')),
                SelectFilter::make('status')
                    ->label(__('capell-admin::users_list.columns.status'))
                    ->options(UserAccountStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? UserListState::whereStatus($query, UserAccountStatus::from((string) $data['value']))
                        : $query),
                ...($tracksTwoFactor ? [
                    TernaryFilter::make('two_factor')
                        ->label(__('capell-admin::users_list.columns.two_factor'))
                        ->trueLabel(__('capell-admin::users_list.two_factor_on'))
                        ->falseLabel(__('capell-admin::users_list.two_factor_off'))
                        ->queries(
                            true: fn (Builder $query): Builder => UserListState::whereTwoFactor($query, enabled: true),
                            false: fn (Builder $query): Builder => UserListState::whereTwoFactor($query, enabled: false),
                            blank: fn (Builder $query): Builder => $query,
                        ),
                ] : []),
                ...($tracksLastSignIn ? [
                    Filter::make('inactive')
                        ->label(__('capell-admin::users_list.inactive_filter', ['days' => UserListState::INACTIVE_AFTER_DAYS]))
                        ->toggle()
                        ->query(fn (Builder $query): Builder => UserListState::whereInactive($query)),
                ] : []),
                ...($hasEmailVerifiedAt ? [
                    TernaryFilter::make('email_verified_at')
                        ->label(__('capell-admin::table.email_verified_at'))
                        ->trueLabel(__('capell-admin::table.verified'))
                        ->falseLabel(__('capell-admin::table.unverified'))
                        ->nullable(),
                ] : []),
                ...self::extenderFilters(),
            ])
            ->recordActions([
                Impersonate::make()
                    ->label(__('capell-admin::button.act_as_owner'))
                    ->hidden(fn (): bool => ! self::supportActionsBridgeEnabled()),
                ...self::extenderRecordActions(),
                EditAction::make()->label(__('capell-admin::button.edit_user')),
                ActionGroup::make([
                    Action::make('resend-invitation')
                        ->label(__('capell-admin::invitations.resend.label'))
                        ->icon('heroicon-o-envelope')
                        ->requiresConfirmation()
                        ->modalHeading(__('capell-admin::invitations.resend.heading'))
                        ->modalDescription(fn (?Model $record): string => __('capell-admin::invitations.resend.description', ['email' => (string) $record?->getAttribute('email')]))
                        ->modalSubmitActionLabel(__('capell-admin::invitations.resend.submit'))
                        ->visible(fn (?Model $record): bool => $record instanceof Model && self::canResendInvitation($record))
                        ->action(function (Model $record): void {
                            $actor = auth()->user();

                            abort_unless(
                                $actor instanceof Authenticatable && $record instanceof Authenticatable,
                                403,
                            );

                            ResendUserInvitationAction::run($record, $actor);

                            Notification::make()
                                ->title(__('capell-admin::invitations.resend.sent_title'))
                                ->success()
                                ->send();
                        }),
                    Action::make('edit-role')
                        ->label(__('capell-admin::button.edit_role_permissions'))
                        ->modalDescription(__('capell-admin::generic.shared_role_permissions_notice'))
                        ->icon('heroicon-o-shield-check')
                        ->visible(function (Model $record) use (&$scopedRoleIds): bool {
                            $scopedRoleIds ??= array_values(RoleResource::getEloquentQuery()->pluck('id')
                                ->filter(fn (mixed $id): bool => is_int($id) || is_string($id))
                                ->all());

                            return self::editableRoles($record, $scopedRoleIds) !== [];
                        })
                        ->schema([
                            Select::make('role_id')
                                ->label(__('capell-admin::table.role'))
                                ->options(fn (Model $record): array => self::editableRoleOptions($record))
                                ->required()
                                ->native(false),
                        ])
                        ->action(function (array $data, Model $record, Action $action): void {
                            $role = collect(self::editableRoles($record))
                                ->firstWhere('id', (int) $data['role_id']);

                            abort_unless($role instanceof Role, 403);

                            $action->redirect(RoleResource::getUrl('edit', ['record' => $role]));
                        }),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                ...self::extenderToolbarActions(),
                ...($tracksTwoFactor ? [self::twoFactorReminderBulkAction()] : []),
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->before(function (DeleteBulkAction $action, Collection $records): void {
                        $refusal = SuperAdminProtection::deletionRefusal(auth()->user(), $records);

                        if ($refusal !== null) {
                            Notification::make()->title($refusal)->danger()->send();

                            $action->cancel();
                        }
                    }),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_users'))
            ->emptyStateDescription(__('capell-admin::generic.no_users_description'))
            ->emptyStateIcon('heroicon-o-users');
    }

    private static function twoFactorReminderBulkAction(): BulkAction
    {
        return BulkAction::make('remind-two-factor')
            ->label(__('capell-admin::users_list.two_factor_reminder.label'))
            ->icon('heroicon-o-shield-exclamation')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::users_list.two_factor_reminder.heading'))
            ->modalDescription(__('capell-admin::users_list.two_factor_reminder.description'))
            ->modalSubmitActionLabel(__('capell-admin::users_list.two_factor_reminder.submit'))
            ->authorizeIndividualRecords('update')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                $actor = auth()->user();

                abort_unless($actor instanceof Authenticatable, 403);

                $sent = SendTwoFactorRemindersAction::run($records, $actor);
                $skipped = $records->count() - $sent;

                Notification::make()
                    ->title(trans_choice('capell-admin::users_list.two_factor_reminder.sent', $sent, ['count' => $sent]))
                    ->body($skipped > 0 ? trans_choice('capell-admin::users_list.two_factor_reminder.skipped', $skipped, ['count' => $skipped]) : null)
                    ->success()
                    ->send();
            });
    }

    private static function usersTableHasColumn(Table $table, string $column): bool
    {
        $model = self::userModel($table);

        return $model instanceof Model
            && Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), $column);
    }

    private static function userModel(Table $table): mixed
    {
        // Ask the resource the page belongs to: a host may register a replacement users resource with its own model.
        $livewire = $table->getLivewire();
        $resource = $livewire instanceof ListRecords ? $livewire::getResource() : UserResource::class;

        return resolve($resource::getModel());
    }

    private static function canResendInvitation(Model $record): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable
            && $record instanceof Authenticatable
            && ResendUserInvitationAction::canResend($record, $actor);
    }

    /**
     * @return array<int, Column>
     */
    private static function extenderColumns(): array
    {
        return resolve(UserResourceBridgeResolver::class)->columns(self::userSchemaContext());
    }

    /**
     * @return array<int, BaseFilter>
     */
    private static function extenderFilters(): array
    {
        return resolve(UserResourceBridgeResolver::class)->filters(self::userSchemaContext());
    }

    /**
     * @return array<int, Action>
     */
    private static function extenderRecordActions(): array
    {
        return resolve(UserResourceBridgeResolver::class)->recordActions(self::userSchemaContext());
    }

    /**
     * @return array<int, Action>
     */
    private static function extenderToolbarActions(): array
    {
        return resolve(UserResourceBridgeResolver::class)->toolbarActions(self::userSchemaContext());
    }

    private static function userSchemaContext(): UserSchemaContextData
    {
        return UserSchemaContextData::forCreate(resourceName: 'users');
    }

    private static function supportActionsBridgeEnabled(): bool
    {
        return AdminSettings::instance()->enable_support_actions_user_bridge;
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
        return collect(self::editableRoles($record))
            ->mapWithKeys(fn (Role $role): array => [$role->getKey() => RoleLabel::label($role->name) . ' — ' . (
                $role->getAttribute((string) config('permission.column_names.team_foreign_key', 'team_id')) === null
                    ? __('capell-admin::generic.role_scope_global')
                    : __('capell-admin::generic.role_scope_site', ['site' => $role->getAttribute((string) config('permission.column_names.team_foreign_key', 'team_id'))])
            )])
            ->all();
    }
}
