<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Tables;

use Capell\Admin\Actions\Users\SendTwoFactorRemindersAction;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Users\Actions\UserAccountActions;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Bridges\UserResourceBridgeResolver;
use Capell\Admin\Support\Users\ListedRoles;
use Capell\Admin\Support\Users\OutrankingRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Override;
use RuntimeException;
use Throwable;

class UsersTable implements TableConfigurator
{
    /** People with a role who have no site or cannot sign in. */
    public const string CANNOT_WORK_FILTER = 'cannot_work';

    #[Override]
    public static function configure(Table $table): Table
    {
        // Hosts may keep their own users table without Laravel's email_verified_at column.
        $hasEmailVerifiedAt = self::usersTableHasColumn($table, 'email_verified_at');
        // Bio is a Capell column; a host's own users table may not have it, and searching it would fail.
        $hasBio = self::usersTableHasColumn($table, 'bio');
        $userModel = self::userModel($table);
        $tracksTwoFactor = $userModel instanceof Model && UserListState::tracksTwoFactor($userModel);
        $tracksLastSignIn = $userModel instanceof Model && UserListState::tracksLastSignIn($userModel);
        // Read once per render so the status column costs three queries, not three per row, and the role column one.
        $pendingEmails = null;
        $adminAccessIds = false;
        $noSiteIds = null;
        $roleNames = [];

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
                    ->state(function (Model $record, HasTable $livewire) use (&$roleNames): array {
                        $key = (string) $record->getKey();

                        if (! isset($roleNames[$key])) {
                            $roleNames = ListedRoles::namesFor([$record, ...self::listedPeople($livewire)], auth()->user());
                        }

                        return $roleNames[$key];
                    })
                    ->formatStateUsing(fn (string $state): string => RoleLabel::label($state))
                    ->badge()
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
                    ->description(function (Model $record) use (&$noSiteIds): ?string {
                        $noSiteIds ??= UserListState::noSiteUserIds($record);

                        return isset($noSiteIds[(string) $record->getKey()])
                            ? (string) __('capell-admin::users_list.no_site_yet')
                            : null;
                    })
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
                    ->label(__('capell-admin::table.role'))
                    ->options(fn (): array => ListedRoles::options(auth()->user()))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? ListedRoles::whereHolds($query, (string) $data['value'], auth()->user())
                        : $query),
                SelectFilter::make('status')
                    ->label(__('capell-admin::users_list.columns.status'))
                    ->options(UserAccountStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? UserListState::whereStatus($query, UserAccountStatus::from((string) $data['value']))
                        : $query),
                // Site Health links here with the same people it counted.
                Filter::make(self::CANNOT_WORK_FILTER)
                    ->label(__('capell-admin::users_list.cannot_work_filter'))
                    ->toggle()
                    ->visible(! InstallMode::isEmbedded())
                    ->query(fn (Builder $query): Builder => UserListState::whereCannotWork($query)),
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
                ...self::extenderRecordActions(),
                EditAction::make()
                    ->label(__('capell-admin::button.edit_user'))
                    ->authorizationTooltip()
                    ->authorizationMessage(fn (Model $record): ?string => OutrankingRoles::notice(auth()->user(), $record)),
                UserAccountActions::group(),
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
                    })
                    ->using(self::deletePeople(...)),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_users'))
            ->emptyStateIcon('heroicon-o-users');
    }

    /**
     * Deletes each person together with what follows from it. When a listener fails or refuses, that person stays as
     * they were and the message after the action counts them as not deleted; the others are still deleted.
     *
     * @param  Collection<int, Model>  $records
     */
    private static function deletePeople(DeleteBulkAction $action, Collection $records): void
    {
        foreach ($records as $record) {
            try {
                $record->getConnection()->transaction(static function () use ($record): void {
                    // A refusal without an error is undone too: the person's roles may be gone by then.
                    throw_unless($record->delete(), RuntimeException::class, 'Something refused the deletion of a user.');
                });
            } catch (Throwable $exception) {
                report($exception);

                // Work that waits for the commit, such as a queued job, can fail when the person is already gone.
                if (self::isStillThere($record)) {
                    $action->reportBulkProcessingFailure(
                        'deletion-undone',
                        static fn (int $count): string => trans_choice('capell-admin::users_list.deletion_undone', $count, ['count' => $count]),
                    );
                }
            }
        }
    }

    private static function isStillThere(Model $record): bool
    {
        return $record->newQuery()->whereKey($record->getKey())->exists();
    }

    /** @return list<Model> the people on the page being shown */
    private static function listedPeople(HasTable $livewire): array
    {
        $records = $livewire->getTableRecords();

        return array_values(array_filter(
            $records instanceof Paginator || $records instanceof CursorPaginator ? $records->items() : $records->all(),
            static fn (mixed $record): bool => $record instanceof Model,
        ));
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
}
