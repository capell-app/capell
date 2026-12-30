<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Roles\Pages;

use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole as ShieldEditRole;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Shield\BuildRolePermissionChangeSetAction;
use Capell\Admin\Actions\Shield\LogRolePermissionChangesAction;
use Capell\Admin\Actions\Shield\ResetRoleToDefaultPermissionsAction;
use Capell\Admin\Actions\Shield\ResolveDefaultRolePermissionsAction;
use Capell\Admin\Actions\Shield\ResolvePackagePermissionsHeldByRoleAction;
use Capell\Admin\Data\Shield\RolePermissionChangeSetData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\KeepsNewerSavesStepByStep;
use Capell\Admin\Filament\Resources\Roles\Pages\Concerns\HasTopFormActions;
use Capell\Admin\Filament\Resources\Roles\Pages\Concerns\RefusesPermissionsBeyondTheEditors;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Support\Roles\PageTypesKeptForRoles;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class EditRole extends ShieldEditRole
{
    use HasPrimaryHeaderAction;
    use HasTopFormActions;
    use KeepsNewerSavesStepByStep;
    use RefusesPermissionsBeyondTheEditors;

    protected static string $resource = RoleResource::class;

    /**
     * @var list<string>|null
     */
    private ?array $permissionNamesBeforeSave = null;

    #[Override]
    public function getFormActionsContentComponent(): Component
    {
        $component = parent::getFormActionsContentComponent();

        if (! $component instanceof Actions) {
            return $component;
        }

        return $component->aboveContent(
            Text::make(fn (): string => $this->permissionChangePreview())
                ->color('gray'),
        )
            // What a default role can do is fixed, and so is its name: there is nothing to save.
            ->hidden(fn (): bool => RoleResource::isDefaultRole($this->roleRecord()));
    }

    public function permissionChangePreview(): string
    {
        $changeSet = $this->previewPermissionChangeSet();

        if (! $changeSet->hasChanges()) {
            return (string) __('capell-admin::generic.role_permissions_no_changes');
        }

        return (string) __('capell-admin::generic.role_permissions_change_summary', [
            'added' => count($changeSet->added),
            'removed' => count($changeSet->removed),
        ]);
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    #[Override]
    protected function getActions(): array
    {
        return [
            Action::make('resetRolePermissions')
                ->label(__('capell-admin::button.reset_role_permissions'))
                ->icon(Heroicon::ArrowPath)
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading(__('capell-admin::generic.reset_role_permissions_heading'))
                ->modalDescription(__('capell-admin::generic.reset_role_permissions_description'))
                ->visible(fn (): bool => $this->canBeSetBack())
                ->authorize('update')
                ->action(function (): void {
                    $actor = auth()->user();
                    $role = $this->roleRecord();

                    $this->refuseRoleBeyondTheEditors($role);
                    $this->refusePermissionsBeyondTheEditors(
                        ResolveDefaultRolePermissionsAction::run($role->name, $role->guard_name),
                        $role->getAttribute((string) config('permission.column_names.team_foreign_key', 'team_id')),
                    );

                    ResetRoleToDefaultPermissionsAction::run(
                        $this->getRecord(),
                        $actor instanceof Model ? $actor : null,
                    );

                    $this->fillForm();

                    Notification::make()
                        ->title(__('capell-admin::generic.reset_role_permissions_success'))
                        ->success()
                        ->send();
                }),
            // The list hides the delete action by the same rule.
            DeleteAction::make()
                ->hidden(fn (): bool => ! RoleResource::canBeDeletedBySignedInPerson($this->roleRecord()))
                ->before(function (DeleteAction $action): void {
                    PageTypesKeptForRoles::refuseDeleting($action, [$this->roleRecord()]);
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->refuseAnotherGuard($data);
        $this->refuseRoleBeyondTheEditors($this->roleRecord());

        $this->permissionNamesBeforeSave = $this->permissionNamesForRole();

        $mutated = parent::mutateFormDataBeforeSave($data);

        // A default role shows no permission grid, so it keeps exactly what it holds.
        $this->permissions = RoleResource::isDefaultRole($this->roleRecord())
            ? collect($this->permissionNamesBeforeSave)
            : $this->permissions->merge($this->permissionNamesNotOnTheForm())->unique()->values();

        $this->refusePermissionsBeyondTheEditors(
            $this->permissions,
            $this->roleRecord()->getAttribute((string) config('permission.column_names.team_foreign_key', 'team_id')),
        );

        return $mutated;
    }

    #[Override]
    protected function afterSave(): void
    {
        parent::afterSave();

        if ($this->permissionNamesBeforeSave !== null) {
            $this->getRecord()->refresh()->load('permissions');

            LogRolePermissionChangesAction::run(
                $this->getRecord(),
                $this->buildPermissionChangeSet($this->permissionNamesBeforeSave, $this->permissionNamesForRole()),
                auth()->user() instanceof Model ? auth()->user() : null,
            );
        }

        // Another request may have read the permissions while this save was not stored yet.
        DB::afterCommit(static fn () => resolve(PermissionRegistrar::class)->forgetCachedPermissions());
    }

    private function isBuiltInRole(): bool
    {
        return RolePreset::forRoleName($this->roleRecord()->name) instanceof RolePreset
            || $this->roleRecord()->name === config('capell.roles.super_admin', 'super_admin');
    }

    /** A default role that holds exactly its own permissions has nothing to set back. */
    private function canBeSetBack(): bool
    {
        $role = $this->roleRecord();

        if (! RoleResource::isDefaultRole($role)) {
            return $this->isBuiltInRole();
        }

        $afterReset = $this->normalizePermissionNames([
            ...ResolveDefaultRolePermissionsAction::run($role->name, $role->guard_name),
            ...ResolvePackagePermissionsHeldByRoleAction::run($role),
        ]);

        return $afterReset !== $this->permissionNamesForRole();
    }

    /**
     * @return list<string>
     */
    private function permissionNamesForRole(): array
    {
        return $this->normalizePermissionNames($this->roleRecord()->permissions()->pluck('name'));
    }

    private function roleRecord(): Role
    {
        $record = $this->getRecord();

        throw_unless($record instanceof Role, RuntimeException::class, 'Shield role editor record must be a role.');

        return $record;
    }

    private function previewPermissionChangeSet(): RolePermissionChangeSetData
    {
        $formState = is_array($this->data) ? $this->data : [];
        $changeSet = BuildRolePermissionChangeSetAction::run($this->getRecord(), $formState);
        $after = $this->normalizePermissionNames([
            ...$this->selectedPermissionNamesFromFormState($formState),
            ...$this->permissionNamesNotOnTheForm(),
        ]);

        return $this->buildPermissionChangeSet($changeSet->before, $after);
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function buildPermissionChangeSet(array $before, array $after): RolePermissionChangeSetData
    {
        return new RolePermissionChangeSetData(
            before: $before,
            after: $after,
            added: array_values(array_diff($after, $before)),
            removed: array_values(array_diff($before, $after)),
            unchanged: array_values(array_intersect($before, $after)),
        );
    }

    /**
     * @param  Collection<int, string>|array<int, string>  $permissionNames
     * @return list<string>
     */
    private function normalizePermissionNames(Collection|array $permissionNames): array
    {
        return array_values(collect($permissionNames)
            ->filter(fn (mixed $permissionName): bool => is_string($permissionName) && $permissionName !== '')
            ->unique()
            ->sort()
            ->values()
            ->all());
    }

    /**
     * What the role holds but no list on the form shows, such as a package's own permission. The
     * person saving cannot see it, so a save never takes it away.
     *
     * @return list<string>
     */
    private function permissionNamesNotOnTheForm(): array
    {
        $shown = [];

        foreach ($this->form->getFlatComponents() as $component) {
            if ($component instanceof CheckboxList) {
                $shown = [...$shown, ...array_map(strval(...), array_keys($component->getOptions()))];
            }
        }

        return array_values(array_diff($this->permissionNamesForRole(), $shown));
    }

    /**
     * A role stays on the guard it was made for, because the people who hold it hold it there. The
     * form keeps the guard in a hidden field.
     *
     * @param  array<string, mixed>  $data
     */
    private function refuseAnotherGuard(array $data): void
    {
        $guardName = $this->roleRecord()->guard_name;

        // Shield reads the raw form state when it saves the permissions, so both are checked.
        if (($data['guard_name'] ?? null) === $guardName && ($this->data['guard_name'] ?? null) === $guardName) {
            return;
        }

        throw ValidationException::withMessages(['data.name' => (string) __('capell-admin::generic.role_guard_fixed')]);
    }

    /**
     * @param  array<string, mixed>  $formState
     * @return list<string>
     */
    private function selectedPermissionNamesFromFormState(array $formState): array
    {
        return array_values(collect($formState)
            ->except(['name', 'guard_name', 'select_all', Utils::getTenantModelForeignKey()])
            ->filter(fn (mixed $value): bool => is_array($value))
            ->flatten()
            ->filter(fn (mixed $permissionName): bool => is_string($permissionName) && $permissionName !== '')
            ->unique()
            ->sort()
            ->values()
            ->all());
    }
}
