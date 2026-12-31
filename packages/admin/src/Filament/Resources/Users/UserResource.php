<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\Pages\RoleTemplates;
use Capell\Admin\Filament\Resources\Users\Schemas\UserForm;
use Capell\Admin\Filament\Resources\Users\Tables\UsersTable;
use Capell\Admin\Support\Users\ListedRoles;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Admin\Support\Users\UserListState;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class UserResource extends Resource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Users;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $formConfigurator = UserForm::class;

    protected static string $tableConfigurator = UsersTable::class;

    protected static ?int $navigationSort = -70;

    /**
     * @return class-string<Authenticatable>
     */
    #[Override]
    public static function getModel(): string
    {
        return config('auth.providers.users.model');
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SiteUserVisibility::scope(parent::getEloquentQuery(), auth()->user());
    }

    /**
     * The people the list shows the actor: only the accounts they may see.
     *
     * @return Builder<Model>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        return static::getEloquentQuery()->setEagerLoads([]);
    }

    #[Override]
    public static function listKitTiles(): array
    {
        $tiles = [
            self::roleTile('super_admins', (string) __('capell-admin::users_list.tiles.super_admins'), UserListState::superAdminRoleName(), 'heroicon-o-shield-check', 'primary'),
            self::roleTile('editors', (string) __('capell-admin::users_list.tiles.editors'), UserListState::editorRoleName(), 'heroicon-o-pencil-square', 'info'),
            ListKitTile::make('invited')
                ->label(__('capell-admin::users_list.tiles.pending_invites'))
                ->icon('heroicon-o-envelope')
                ->color('warning')
                ->query(static fn (Builder $query): Builder => UserListState::whereStatus($query, UserAccountStatus::Invited))
                ->filters(['status' => ['value' => UserAccountStatus::Invited->value]]),
            ListKitTile::make('no_admin_access')
                ->label(__('capell-admin::users_list.tiles.no_admin_access'))
                ->icon('heroicon-o-no-symbol')
                ->color('gray')
                ->query(static fn (Builder $query): Builder => UserListState::whereStatus($query, UserAccountStatus::NoAdminAccess))
                ->filters(['status' => ['value' => UserAccountStatus::NoAdminAccess->value]]),
        ];

        $model = new (static::getModel());

        if ($model instanceof Model && UserListState::tracksLastSignIn($model)) {
            $tiles[] = ListKitTile::make('inactive')
                ->label(__('capell-admin::users_list.tiles.inactive'))
                ->icon('heroicon-o-moon')
                ->color('gray')
                ->query(static fn (Builder $query): Builder => UserListState::whereInactive($query))
                ->filters(['inactive' => ['isActive' => true]]);
        }

        if ($model instanceof Model && UserListState::tracksTwoFactor($model)) {
            $tiles[] = ListKitTile::make('two_factor_off')
                ->label(__('capell-admin::users_list.tiles.two_factor_off'))
                ->icon('heroicon-o-lock-open')
                ->color('danger')
                ->query(static fn (Builder $query): Builder => UserListState::whereTwoFactor($query, enabled: false))
                ->filters(['two_factor' => ['value' => '0']]);
        }

        return $tiles;
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.user');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-admin::navigation.users'));
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Users;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'edit' => EditUser::route('/{record}/edit'),
            'role-templates' => RoleTemplates::route('/roles-explained'),
        ];
    }

    #[Override]
    public static function getRelations(): array
    {
        return [];
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-admin::model_labels.users');
    }

    private static function roleTile(string $key, string $label, string $roleName, string $icon, string $color): ListKitTile
    {
        $roleId = UserListState::globalRoleId($roleName);

        return ListKitTile::make($key)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->query(static fn (Builder $query): Builder => $roleId === null ? $query->whereRaw('1 = 0') : ListedRoles::whereHolds($query, $roleId, auth()->user()))
            ->filters($roleId === null ? [] : ['roles' => ['value' => (string) $roleId]]);
    }
}
