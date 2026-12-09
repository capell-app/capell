<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Roles;

use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\Pages\ViewRole;
use Capell\Admin\Filament\Resources\Roles\Schemas\RolePermissionPresetsSchema;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Override;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use UnitEnum;

class RoleResource extends ShieldRoleResource
{
    /** @return Builder<Model> */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $actor = auth()->user();

        if (! config('permission.teams') || ($actor !== null && SiteAccess::forActor($actor)->isGlobal())) {
            return $query;
        }

        $team = resolve(PermissionRegistrar::class)->getPermissionsTeamId();

        // Global role templates affect every site's grants and are managed by
        // global administrators. Site operators can edit only their own roles.
        return $team === null ? $query->whereRaw('1 = 0')
            : $query->where((string) config('permission.column_names.team_foreign_key', 'team_id'), $team);
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Users;
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.role');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.roles');
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return (string) __('capell-admin::navigation.users');
    }

    #[Override]
    public static function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table
            ->columns(self::columnsWithUsersAndFriendlyDates($table))
            ->recordUrl(fn (Role $record): ?string => static::canEdit($record) ? static::getUrl('edit', ['record' => $record]) : null)
            ->recordActions([
                ActionGroup::make([
                    self::updatePermissionsAction(),
                    DeleteAction::make()
                        ->hidden(fn (Role $record): bool => self::isSystemRole($record)),
                ])->color('gray'),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->before(function (DeleteBulkAction $action, Collection $records): void {
                        if ($records->contains(fn (Role $role): bool => self::isSystemRole($role))) {
                            Notification::make()
                                ->title(__('capell-admin::generic.role_system_not_deletable'))
                                ->warning()
                                ->send();

                            $action->cancel();
                        }
                    }),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_roles'))
            ->emptyStateDescription(__('capell-admin::generic.no_roles_description'))
            ->emptyStateIcon('heroicon-o-shield-check');
    }

    #[Override]
    public static function getSelectAllFormComponent(): Toggle
    {
        $component = parent::getSelectAllFormComponent();

        throw_unless($component instanceof Toggle, RuntimeException::class);

        return $component
            // Shield's own callback ticks or clears every list first; then show the preset each list matches.
            ->afterStateUpdated(fn (Get $get, Set $set) => RolePermissionPresetsSchema::syncPresetsFromTicks($get, $set))
            ->label(__('capell-admin::generic.role_select_all_permissions'))
            ->helperText(
                __('capell-admin::generic.role_select_all_permissions_help') . ' ' .
                __('capell-admin::generic.role_permissions_search_help') . ' ' .
                __('capell-admin::generic.role_select_all_permissions_clear_warning'),
            );
    }

    /** The template picker and summary line sit above Shield's permission tabs. */
    #[Override]
    public static function getShieldFormComponents(): Component
    {
        return Group::make([
            RolePermissionPresetsSchema::templateAndSummary(),
            parent::getShieldFormComponents(),
        ])->columnSpanFull();
    }

    #[Override]
    public static function getTabFormComponentForResources(): Component
    {
        return RolePermissionPresetsSchema::resourcesTab();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'view' => ViewRole::route('/{record}'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    /**
     * The built-in roles the admin relies on: they cannot be deleted from the list.
     */
    public static function isSystemRole(Role $role): bool
    {
        return in_array($role->name, [
            UserListState::superAdminRoleName(),
            UserListState::editorRoleName(),
            Utils::getPanelUserRoleName(),
        ], true);
    }

    /**
     * Shield's columns, with the date shown as "3 days ago" (the exact time on hover) and
     * a count of the people holding the role.
     *
     * @return list<Column>
     */
    private static function columnsWithUsersAndFriendlyDates(Table $table): array
    {
        $columns = [];

        foreach ($table->getColumns() as $column) {
            if ($column instanceof TextColumn && $column->getName() === 'updated_at') {
                $columns[] = TextColumn::make('users_count')
                    ->label(__('capell-admin::table.users'))
                    ->counts(['users' => static fn (Builder $users): Builder => SiteUserVisibility::scope($users, auth()->user())])
                    ->badge()
                    ->color('gray');
                $column->since()->dateTimeTooltip();
            }

            $columns[] = $column;
        }

        return $columns;
    }

    private static function updatePermissionsAction(): Action
    {
        return Action::make('updatePermissions')
            ->label(__('capell-admin::button.update_permissions'))
            ->icon(Heroicon::ShieldCheck)
            ->authorize('update')
            ->url(fn (Role $record): string => static::getUrl('edit', ['record' => $record]));
    }
}
