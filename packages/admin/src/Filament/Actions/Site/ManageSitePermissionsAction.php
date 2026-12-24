<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Site;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Data\SitePermissions\SitePermissionsReviewData;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Override;
use Spatie\Permission\Models\Role;

final class ManageSitePermissionsAction extends Action
{
    /** @var array<int, array<int, string>> */
    private array $roleOptions = [];

    /** @var array<int, array<int, list<int>>> */
    private array $lockedRoles = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::button.manage_site_permissions'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->modalHeading(__('capell-admin::form.site_permissions'))
            ->modalDescription(__('capell-admin::generic.site_permissions_modal_description'))
            // It gives the application's own roles. In a host's panel Capell has roles of its own: see PeoplePage.
            ->visible(fn (?Model $record): bool => ! InstallMode::isEmbedded()
                && $record instanceof Site
                && auth()->user()?->can('managePermissions', $record) === true)
            ->fillForm(fn (Site $record): array => [
                'assignments' => $this->editableAssignments($record),
                'baseline' => resolve(SyncSitePermissionsAction::class)->baseline($record),
            ])
            ->steps([
                Step::make(__('capell-admin::site_permissions.assignments'))
                    ->schema([
                        Hidden::make('baseline'),
                        Hidden::make('review_token'),
                        Repeater::make('assignments')
                            ->hiddenLabel()
                            ->addActionLabel(__('capell-admin::site_permissions.add_person'))
                            ->columns()
                            ->schema([
                                Select::make('user_id')
                                    ->label(__('capell-admin::form.site_permissions_user'))
                                    ->options(fn (Site $record): array => $this->userOptions($record))
                                    ->searchable()
                                    ->required()
                                    ->distinct(),
                                Select::make('role_ids')
                                    ->label(__('capell-admin::form.site_permissions_roles'))
                                    ->options(fn (Site $record): array => $this->roleOptions($record))
                                    ->multiple()
                                    ->required(fn (Site $record, Get $get): bool => $this->lockedRolesNotice($record, $get('user_id')) === null),
                                Text::make(fn (Site $record, Get $get): ?string => $this->lockedRolesNotice($record, $get('user_id')))
                                    ->color('gray')
                                    ->columnSpanFull()
                                    ->visible(fn (Site $record, Get $get): bool => $this->lockedRolesNotice($record, $get('user_id')) !== null),
                            ]),
                    ])
                    ->afterValidation(function (Site $record, Get $get, Set $set): void {
                        $actor = auth()->user();
                        throw_unless($actor instanceof User, AuthorizationException::class);
                        $review = $this->withFormErrors(fn (): SitePermissionsReviewData => resolve(SyncSitePermissionsAction::class)->review(
                            $actor,
                            $record,
                            $this->input($record, (array) $get('assignments')),
                            baseline: (string) $get('baseline'),
                        ));
                        $set('review_token', $review->confirmationToken());
                        $set('confirm_revocations', false);
                    }),
                Step::make(__('capell-admin::site_permissions.review'))
                    ->schema([
                        View::make('capell-admin::components.site-permissions-review')
                            ->viewData(fn (Get $get): array => [
                                'review' => filled($get('review_token'))
                                    ? SitePermissionsReviewData::fromConfirmationToken((string) $get('review_token'))
                                    : null,
                            ]),
                        Checkbox::make('confirm_revocations')
                            ->label(__('capell-admin::site_permissions.confirm_revocations'))
                            ->accepted()
                            ->required()
                            ->visible(fn (Get $get): bool => filled($get('review_token'))
                                && SitePermissionsReviewData::fromConfirmationToken((string) $get('review_token'))->revocations !== []),
                    ]),
            ])
            ->action(function (Site $record, array $data): void {
                $actor = auth()->user();

                throw_unless($actor instanceof User, AuthorizationException::class);

                /** @var array<string, mixed> $data */
                $this->withFormErrors(fn () => SyncSitePermissionsAction::run(
                    actor: $actor,
                    site: $record,
                    input: $this->input($record, (array) ($data['assignments'] ?? [])),
                    confirmationToken: is_string($data['review_token'] ?? null) ? $data['review_token'] : null,
                ));
            });
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return 'manage_site_permissions';
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    private function withFormErrors(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (ValidationException $validationException) {
            $livewire = $this->getHasActionsLivewire();
            throw_if(! $livewire instanceof HasActions, LogicException::class, 'Site permission form errors require a mounted action.');
            $schemaName = $livewire->getMountedActionSchemaName();
            /** @var Schema $schema */
            $schema = $livewire->{$schemaName};
            $statePath = $schema->getStatePath();

            throw ValidationException::withMessages(collect($validationException->errors())
                ->mapWithKeys(fn (array $messages, string $key): array => [$statePath . '.' . $key => $messages])
                ->all());
        }
    }

    /**
     * @return array<int, array{user_id: int, role_ids: array<int>}>
     */
    private function assignmentsFor(Site $site): array
    {
        $userModel = $this->userModelClass();
        $modelHasRolesTable = $this->modelHasRolesTable();
        $teamColumn = $this->teamColumn();
        $modelTypes = array_values(array_unique([
            $userModel,
            (new $userModel)->getMorphClass(),
        ]));

        $rows = DB::table($modelHasRolesTable)
            ->where($teamColumn, $site->getKey())
            ->whereIn('model_type', $modelTypes)
            ->orderBy('model_id')
            ->get(['model_id', 'role_id']);

        $userIds = $rows
            ->pluck('model_id')
            ->map(fn (mixed $userId): int => (int) $userId)
            ->unique()
            ->values()
            ->all();

        if ($userIds === []) {
            return [];
        }

        $existingUserIds = $userModel::query()
            ->whereKey($userIds)
            ->pluck('id')
            ->map(fn (mixed $userId): int => (int) $userId)
            ->all();

        return $rows
            ->whereIn('model_id', $existingUserIds)
            ->groupBy('model_id')
            ->map(fn (Collection $roleRows, int $userId): array => [
                'user_id' => $userId,
                'role_ids' => $roleRows
                    ->pluck('role_id')
                    ->map(fn (mixed $roleId): int => (int) $roleId)
                    ->unique()
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Only the accounts this actor may attach, plus the site's current members
     * so existing assignments keep a readable label.
     *
     * @return array<int, string>
     */
    private function userOptions(Site $site): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        $memberIds = array_column($this->assignmentsFor($site), 'user_id');

        return SiteUserVisibility::pickerQuery($this->userModelClass(), $actor, $memberIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $user): array => [
                (int) $user->getKey() => sprintf('%s <%s>', $user->name, $user->email),
            ])
            ->all();
    }

    /** @return array<int, string> */
    private function roleOptions(Site $site): array
    {
        return $this->roleOptions[(int) $site->getKey()] ??= SiteAccessFields::roleOptions($site->getKey());
    }

    /**
     * The roles each person holds here that allow more than the signed-in person's own. The form
     * shows them but cannot change them, and a save keeps them.
     *
     * @return array<int, list<int>> user id => role ids
     */
    private function lockedRoles(Site $site): array
    {
        if (isset($this->lockedRoles[(int) $site->getKey()])) {
            return $this->lockedRoles[(int) $site->getKey()];
        }

        $locked = [];

        foreach ($this->assignmentsFor($site) as $assignment) {
            $roleIds = array_values(array_diff($assignment['role_ids'], array_keys($this->roleOptions($site))));

            if ($roleIds !== []) {
                $locked[$assignment['user_id']] = $roleIds;
            }
        }

        return $this->lockedRoles[(int) $site->getKey()] = $locked;
    }

    /** @return list<array{user_id: int, role_ids: list<int>}> */
    private function editableAssignments(Site $site): array
    {
        $locked = $this->lockedRoles($site);

        return array_values(array_map(static fn (array $assignment): array => [
            'user_id' => $assignment['user_id'],
            'role_ids' => array_values(array_diff($assignment['role_ids'], $locked[$assignment['user_id']] ?? [])),
        ], $this->assignmentsFor($site)));
    }

    /** @param  array<array-key, mixed>  $assignments */
    private function input(Site $site, array $assignments): SyncSitePermissionsData
    {
        $locked = $this->lockedRoles($site);

        return SyncSitePermissionsData::fromArray(['assignments' => array_map(static function (mixed $assignment) use ($locked): mixed {
            if (! is_array($assignment)) {
                return $assignment;
            }

            $assignment['role_ids'] = [
                ...(is_array($assignment['role_ids'] ?? null) ? $assignment['role_ids'] : []),
                ...($locked[(int) ($assignment['user_id'] ?? 0)] ?? []),
            ];

            return $assignment;
        }, $assignments)]);
    }

    private function lockedRolesNotice(Site $site, mixed $userId): ?string
    {
        $roleIds = is_numeric($userId) ? $this->lockedRoles($site)[(int) $userId] ?? [] : [];

        return $roleIds === [] ? null : (string) __('capell-admin::site_permissions.locked_roles', [
            'roles' => Role::query()->whereKey($roleIds)->orderBy('name')->pluck('name')
                ->map(static fn (string $name): string => RoleLabel::label($name))
                ->implode(', '),
        ]);
    }

    private function modelHasRolesTable(): string
    {
        $tableNames = config('permission.table_names', []);

        return is_array($tableNames) && is_string($tableNames['model_has_roles'] ?? null)
            ? $tableNames['model_has_roles']
            : 'model_has_roles';
    }

    private function teamColumn(): string
    {
        $teamColumn = config('permission.column_names.team_foreign_key', 'team_id');

        return is_string($teamColumn) && $teamColumn !== '' ? $teamColumn : 'team_id';
    }

    /**
     * @return class-string<User>
     */
    private function userModelClass(): string
    {
        $userModel = config('auth.providers.users.model', User::class);

        return is_string($userModel) && is_a($userModel, User::class, true) ? $userModel : User::class;
    }
}
