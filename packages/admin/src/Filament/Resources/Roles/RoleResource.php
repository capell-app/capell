<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Roles;

use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\Pages\ViewRole;
use Capell\Admin\Filament\Resources\Roles\Schemas\RolePermissionPresetsSchema;
use Capell\Admin\Support\Permissions\InstallationRights;
use Capell\Admin\Support\Roles\HeldPermissionNames;
use Capell\Admin\Support\Roles\PageTypesKeptForRoles;
use Capell\Admin\Support\Shield\RolePermissionCeiling;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use Livewire\Component as Livewire;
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
        // The panel-user role only lets someone in, so it is not a role anyone chooses or edits here.
        $query = HiddenRoles::exclude(parent::getEloquentQuery());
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

    /** Shield's own label key cannot be resolved (a dotted key in a PHP lang file), so use the plural label like any resource. */
    #[Override]
    public static function getNavigationLabel(): string
    {
        return Str::headline(static::getPluralModelLabel());
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return (string) __('capell-admin::navigation.users');
    }

    /**
     * Name and the select-all toggle only: the guard is always the panel's, so it is saved but never shown.
     * Shield's team picker is left out: Capell scopes roles by site through the permission team, not Filament tenancy.
     */
    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->schema([
                    TextInput::make('name')
                        ->label(__('filament-shield::filament-shield.field.name'))
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule): Unique => Utils::isTenancyEnabled() ? $rule->where(Utils::getTenantModelForeignKey(), Filament::getTenant()?->getKey()) : $rule,
                        )
                        ->required()
                        ->maxLength(255)
                        // A default role is found by its name, so it keeps it.
                        ->disabled(fn (?Model $record): bool => self::isDefaultRole($record))
                        ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $refusal = $record instanceof Model ? SuperAdminProtection::roleRenameRefusal($record, $value, null) : null;

                            if ($refusal !== null) {
                                $fail($refusal);
                            }
                        })
                        ->columnSpanFull(),
                    Hidden::make('guard_name')->default(Utils::getFilamentAuthGuard()),
                    static::getSelectAllFormComponent()
                        ->hidden(fn (?Model $record): bool => self::isDefaultRole($record))
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->columnSpanFull(),
            self::defaultRoleSummary(),
            static::getShieldFormComponents(),
        ]);
    }

    /** Author, Editor and Administrator: the three roles every site has. Only a custom role shows the permission grid. */
    public static function isDefaultRole(?Model $record): bool
    {
        return $record instanceof Role && RolePreset::forRoleName($record->name) instanceof RolePreset;
    }

    #[Override]
    public static function getTabFormComponentForPage(): Component
    {
        return self::withoutBadge(parent::getTabFormComponentForPage());
    }

    #[Override]
    public static function getTabFormComponentForWidget(): Component
    {
        return self::withoutBadge(parent::getTabFormComponentForWidget());
    }

    #[Override]
    public static function getTabFormComponentForCustomPermissions(): Component
    {
        return self::withoutBadge(parent::getTabFormComponentForCustomPermissions());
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
                        ->hidden(fn (Role $record): bool => ! self::canBeDeletedBySignedInPerson($record))
                        ->before(static function (DeleteAction $action, Role $record): void {
                            PageTypesKeptForRoles::refuseDeleting($action, [$record]);
                        }),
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

                        $beyond = $records->reject(fn (Role $role): bool => resolve(RolePermissionCeiling::class)->covers(auth()->user(), $role));

                        if ($beyond->isNotEmpty()) {
                            Notification::make()
                                ->title(__('capell-admin::generic.role_delete_beyond_your_own', [
                                    'roles' => $beyond->map(fn (Role $role): string => RoleLabel::label($role->name))->implode(', '),
                                ]))
                                ->warning()
                                ->send();

                            $action->cancel();
                        }

                        PageTypesKeptForRoles::refuseDeleting($action, $records);
                    }),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_roles'))
            ->emptyStateIcon('heroicon-o-shield-check');
    }

    #[Override]
    public static function getSelectAllFormComponent(): Toggle
    {
        $component = parent::getSelectAllFormComponent();

        throw_unless($component instanceof Toggle, RuntimeException::class);

        return $component
            // The summary line and the count of changes stand outside this field, so the whole form is drawn again.
            ->partiallyRenderAfterStateUpdated(false)
            // Shield's own callback ticks or clears every list first; then show the preset each list matches.
            ->afterStateUpdated(fn (Get $get, Set $set) => RolePermissionPresetsSchema::syncPresetsFromTicks($get, $set))
            ->label(__('capell-admin::generic.role_select_all_permissions'))
            ->helperText(__('capell-admin::generic.role_select_all_permissions_help'));
    }

    /** The template picker and summary line sit above Shield's permission tabs. */
    #[Override]
    public static function getShieldFormComponents(): Component
    {
        return Group::make([
            RolePermissionPresetsSchema::templateAndSummary(),
            parent::getShieldFormComponents(),
        ])
            ->hidden(fn (?Model $record): bool => self::isDefaultRole($record))
            ->columnSpanFull();
    }

    /**
     * Says beside a permission that acts on the whole installation for whom it counts. Shield gives the options as a
     * closure from 4.4 on, and as an array before.
     *
     * @param  array<string, string>|Closure  $options
     * @param  array<string, int|string|null>|int|string|null  $columns
     * @param  array<string, int|string|null>|int|string|null  $columnSpan
     */
    #[Override]
    public static function getCheckboxListFormComponent(string $name, Closure|array $options, bool $searchable = true, array|int|string|null $columns = null, array|int|string|null $columnSpan = null): Component
    {
        $list = parent::getCheckboxListFormComponent(...func_get_args());

        throw_unless($list instanceof CheckboxList, RuntimeException::class);

        // The count of changes above the form follows every tick, so a tick draws more than its own list.
        return $list->partiallyRenderAfterStateUpdated(false)->descriptions(array_fill_keys(
            InstallationRights::names(),
            (string) __('capell-admin::site_permissions.every_site_only'),
        ));
    }

    /** The same for "Select all" above a list. From 4.4 on, Shield's own action draws that list alone. */
    #[Override]
    public static function bulkToggleableAction(Action $action, Component $component, Livewire $livewire, Set $set, bool $resetState = false): void
    {
        $action
            ->livewireClickHandlerEnabled(true)
            ->action(function () use ($component, $livewire, $set, $resetState): void {
                throw_unless($component instanceof CheckboxList, RuntimeException::class);

                $component->state($resetState ? [] : array_keys($component->getOptions()));
                static::toggleSelectAllViaEntities($livewire, $set);
            });
    }

    /**
     * Shield asks the role about each permission on its own, which walks through all it holds every time. Names
     * with a wildcard still go that way, because only the permission package can read them.
     *
     * @param  array<array-key, mixed>  $permissions
     */
    #[Override]
    public static function setPermissionStateForRecordPermissions(Component $component, string $operation, array $permissions, ?Model $record): void
    {
        if (! $record instanceof Role || config('permission.enable_wildcard_permission') === true) {
            parent::setPermissionStateForRecordPermissions($component, $operation, $permissions, $record);

            return;
        }

        if (! in_array($operation, ['edit', 'view'], true) || $permissions === [] || ! $component->isVisible()) {
            return;
        }

        $component->state(array_keys(array_intersect_key($permissions, HeldPermissionNames::of($record))));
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
     * The built-in roles the admin relies on: the super admin, the admin sign-in role and the
     * three default roles every site has. They cannot be deleted from the list.
     */
    public static function isSystemRole(Role $role): bool
    {
        if (self::isDefaultRole($role)) {
            return true;
        }

        return in_array($role->name, [
            UserListState::superAdminRoleName(),
            Utils::getPanelUserRoleName(),
        ], true);
    }

    /** The built-in roles stay, and nobody deletes a role that allows more than their own. */
    public static function canBeDeletedBySignedInPerson(Role $role): bool
    {
        return ! self::isSystemRole($role) && resolve(RolePermissionCeiling::class)->covers(auth()->user(), $role);
    }

    /** What a default role can do, in plain words, in place of the permission grid. */
    private static function defaultRoleSummary(): Section
    {
        $preset = static fn (?Model $record): ?RolePreset => $record instanceof Role ? RolePreset::forRoleName($record->name) : null;

        return Section::make(fn (?Model $record): string => (string) $preset($record)?->label())
            ->description(fn (?Model $record): string => (string) $preset($record)?->description())
            ->visible(fn (?Model $record): bool => self::isDefaultRole($record))
            ->schema([
                Text::make(fn (?Model $record): string => __('capell-admin::role_presets.can_heading') . ': ' . implode('; ', $preset($record)?->canDo() ?? []) . '.'),
                Text::make(fn (?Model $record): string => __('capell-admin::role_presets.cannot_heading') . ': ' . implode('; ', $preset($record)?->cannotDo() ?? []) . '.'),
                Text::make(__('capell-admin::role_presets.custom_hint'))->color('gray'),
            ])
            ->columnSpanFull();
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
            // Every role uses the web guard, so the column only repeats "web".
            if ($column->getName() === 'guard_name') {
                continue;
            }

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

    /** The tab's raw permission count says nothing a person can act on. */
    private static function withoutBadge(Component $tab): Component
    {
        throw_unless($tab instanceof Tab, RuntimeException::class);

        return $tab->badge(null);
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
