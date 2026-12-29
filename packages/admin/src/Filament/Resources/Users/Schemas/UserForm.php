<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Schemas;

use Capell\Admin\Actions\Users\ListAdminLanguageOptionsAction;
use Capell\Admin\Actions\Users\ShouldOfferAdminLanguageChoiceAction;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\UserSchemaHookEnum;
use Capell\Admin\Exceptions\ProtectedAccountException;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Contracts\FormConfigurator;
use Capell\Admin\Filament\Resources\Users\Actions\GiveSiteAccessAction;
use Capell\Admin\Filament\Resources\Users\Actions\SiteRoleActions;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\PersonSiteRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\HasMedia;
use Spatie\Permission\Models\Role;

class UserForm implements FormConfigurator
{
    public static function configure(Schema $schema, mixed $context = null): Schema
    {
        $context = $context instanceof UserSchemaContextData
            ? $context
            : UserSchemaContextData::forCreate();

        return $schema->components(static::getFormSchema($schema, $context))->columns();
    }

    /**
     * @return array<int, Component>
     */
    protected static function getFormSchema(Schema $schema, UserSchemaContextData $context): array
    {
        $pipeline = resolve(AdminSchemaExtensionPipeline::class);

        $identityFields = [
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::BeforeIdentity, $context),

            TextInput::make('name')
                ->label(__('capell-admin::form.name'))
                ->required(),

            TextInput::make('email')
                ->label(__('capell-admin::form.email'))
                ->email()
                ->required(),

            ...self::adminLanguageField($schema),

            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::AfterIdentity, $context),
        ];

        $credentialFields = [
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::BeforeCredentials, $context),

            TextInput::make('password')
                ->label(__('capell-admin::form.password'))
                ->helperText(fn (string $operation): string => self::isCreating($operation) ? (string) __('capell-admin::generic.user_password_info_create') : (string) __('capell-admin::generic.user_password_info'))
                ->password()
                ->maxLength(250)
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->required(fn (string $operation): bool => self::isCreating($operation)),

            TextInput::make('password_confirmation')
                ->label(__('capell-admin::form.password_confirmation'))
                ->helperText(__('capell-admin::generic.user_password_confirmation_info'))
                ->password()
                ->maxLength(250)
                ->dehydrated(false)
                ->required(fn (string $operation): bool => self::isCreating($operation))
                ->requiredWith('password')
                ->same('password'),

            TextInput::make('current_password')
                ->label(__('capell-admin::form.current_password'))
                ->helperText(__('capell-admin::generic.user_current_password_info'))
                ->password()
                ->autocomplete('current-password')
                ->dehydrated(false)
                ->visible(fn (?Model $record): bool => self::isOwnAccount($record) && self::hasPassword($record))
                ->required(fn (Get $get, ?Model $record): bool => self::changesSignIn($get, $record))
                ->rule(fn (): string => 'current_password:' . Filament::getAuthGuard()),

            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::AfterCredentials, $context),
        ];

        $accountFields = [
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::BeforeRoles, $context),
            ...self::developerToolsField($schema),
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::AfterRoles, $context),
        ];

        $profileFields = [
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::BeforeProfile, $context),
        ];

        if (self::userModelSupportsMedia()) {
            $profileFields[] = MediaLibraryFileUpload::make('profile_image')
                ->label(__('capell-admin::form.profile_image'));
        }

        // Bio is a Capell column; a host's replacement users resource may use a table without it.
        if (self::formModelHasColumn($schema, 'bio')) {
            $profileFields[] = Textarea::make('bio')
                ->label(__('capell-admin::form.biography'))
                ->columnSpanFull();
        }

        $profileFields = [
            ...$profileFields,
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::AfterProfile, $context),
        ];

        $mainSections = [
            ...($context->record instanceof Model ? [GiveSiteAccessAction::noSiteCallout($context->record)] : []),

            Section::make(__('capell-admin::form.user_identity'))
                ->description(__('capell-admin::generic.user_identity_description'))
                ->columns()
                ->columnSpanFull()
                ->schema($identityFields),

            Section::make(__('capell-admin::form.user_credentials'))
                ->description(__('capell-admin::generic.user_credentials_description'))
                ->columns()
                ->columnSpanFull()
                ->schema($credentialFields),

            ...self::siteRolesSection($context),

            ...self::siteAccessSection($context),

            self::accountWideRolesSection($context),

            Section::make(__('capell-admin::form.account_settings'))
                ->columns()
                ->columnSpanFull()
                ->hiddenWhenAllChildComponentsHidden()
                ->schema($accountFields),

            Section::make(__('capell-admin::generic.profile'))
                ->description(__('capell-admin::generic.user_profile_description'))
                ->columns()
                ->columnSpanFull()
                ->schema($profileFields),

            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::Footer, $context),
        ];

        return [
            ...$mainSections,
            ...$pipeline->userSidebarComponents($schema, $context),
        ];
    }

    /**
     * What the person can do on each site, with the buttons that change it for a super admin.
     *
     * @return list<Section>
     */
    private static function siteRolesSection(UserSchemaContextData $context): array
    {
        $person = $context->record;

        // An embedded install leaves role assignments to the host.
        if (! $person instanceof Model || ! method_exists($person, 'roles') || InstallMode::isEmbedded()) {
            return [];
        }

        return [
            Section::make(__('capell-admin::site_permissions.person.heading'))
                ->key('siteRoles')
                ->columnSpanFull()
                ->headerActions([
                    SiteRoleActions::changeOnAll($person),
                    SiteRoleActions::removeFromAll($person),
                ])
                ->schema([
                    View::make('capell-admin::filament.resources.users.site-roles')
                        ->key('siteRolesList')
                        ->viewData(fn (): array => ['roles' => PersonSiteRoles::seenBy(auth()->user(), $person)])
                        ->registerActions([
                            SiteRoleActions::changeOnOne($person),
                            SiteRoleActions::removeFromOne($person),
                        ]),
                ]),
        ];
    }

    /**
     * Roles that belong to the whole account rather than to a site. Shown only to a super admin,
     * and folded away for someone who holds none. Roles held on sites are never read or written here.
     */
    private static function accountWideRolesSection(UserSchemaContextData $context): Section
    {
        $person = $context->record;

        return Section::make(__('capell-admin::form.account_wide_roles'))
            ->description(__('capell-admin::generic.account_wide_roles_description'))
            ->columnSpanFull()
            ->visible(fn (): bool => self::canManageRoles())
            ->collapsible()
            ->collapsed(! $person instanceof Model || self::shownAccountWideRoleIds($person) === [])
            ->schema([
                CheckboxList::make('roles')
                    ->label(__('capell-admin::form.account_wide_roles'))
                    ->hiddenLabel()
                    ->helperText(fn (?Model $record): ?string => self::isOwnAccount($record) ? (string) __('capell-admin::site_permissions.person.own_access') : null)
                    ->relationship(
                        name: 'roles',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => self::accountWideRoleOptions($query),
                    )
                    ->loadStateFromRelationshipsUsing(function (CheckboxList $component, ?Model $record): void {
                        $component->state($record instanceof Model ? array_map(strval(...), self::shownAccountWideRoleIds($record)) : []);
                    })
                    ->getOptionLabelFromRecordUsing(fn (Role $record): string => RoleLabel::label($record->name))
                    ->descriptions(fn (): array => self::roleDescriptions())
                    ->columns(['default' => 1, 'lg' => 2])
                    ->gridDirection('row')
                    ->live()
                    ->visible(fn (): bool => self::canManageRoles())
                    ->disabled(fn (?Model $record): bool => self::isOwnAccount($record))
                    ->dehydrated(false)
                    ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $refusal = $record instanceof Model && $record->exists
                            ? self::roleChangeRefusal($record, self::submittedRoleIds($record, $value))
                            : null;

                        if ($refusal !== null) {
                            $fail($refusal);
                        }
                    })
                    ->saveRelationshipsUsing(function (Model $record, mixed $state): void {
                        if (! self::canManageRoles() || ! method_exists($record, 'roles')) {
                            return;
                        }

                        $roleIds = self::submittedRoleIds($record, $state);

                        // The form rule shows this in place; this stops any other caller.
                        $refusal = self::roleChangeRefusal($record, $roleIds);

                        throw_if($refusal !== null, ProtectedAccountException::class, $refusal);

                        AccountWideRoles::sync($record, $roleIds);
                    }),
            ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function accountWideRoleOptions(Builder $query): Builder
    {
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');

        // A role made for one site cannot be held for the whole account.
        return HiddenRoles::exclude($query)
            ->when(UserListState::hasColumn($query->getModel(), $team), fn (Builder $roles): Builder => $roles->whereNull($roles->qualifyColumn($team)))
            ->orderBy('name');
    }

    /** @return list<int> the account-wide roles this person holds that the form offers */
    private static function shownAccountWideRoleIds(Model $person): array
    {
        $offered = self::accountWideRoleOptions(Role::query())->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        return array_values(array_intersect(AccountWideRoles::idsForUser($person), $offered));
    }

    /**
     * What the person would hold after saving: the ticked roles, and any they hold that the form
     * does not offer, such as the one that lets them sign in, so saving never takes those away.
     *
     * @return list<int>
     */
    private static function submittedRoleIds(Model $person, mixed $state): array
    {
        $ticked = is_array($state) ? array_map(intval(...), array_values($state)) : [];
        $notOffered = array_diff(AccountWideRoles::idsForUser($person), self::shownAccountWideRoleIds($person));

        return array_values(array_unique([...$ticked, ...$notOffered]));
    }

    /** @param  list<int>  $roleIds */
    private static function roleChangeRefusal(Model $person, array $roleIds): ?string
    {
        $held = AccountWideRoles::idsForUser($person);
        $changes = array_diff($held, $roleIds) !== [] || array_diff($roleIds, $held) !== [];

        if ($changes && self::isOwnAccount($person)) {
            return (string) __('capell-admin::site_permissions.person.own_access');
        }

        return SuperAdminProtection::roleChangeRefusal($person, $roleIds);
    }

    /** Someone who signs in another way, such as through a provider, has no password to give. */
    private static function hasPassword(?Model $person): bool
    {
        return $person instanceof AuthenticatableContract && filled($person->getAuthPassword());
    }

    private static function changesSignIn(Get $get, ?Model $person): bool
    {
        $address = static fn (mixed $value): string => is_scalar($value) ? Str::lower(trim((string) $value)) : '';

        // Somebody who signed in with a link was never told a password, so they choose their first one without it.
        $beganWithLink = $person instanceof AuthenticatableContract && AdminLoginLinks::sessionBeganWithLink($person);
        $choosesPassword = filled($get('password')) && ! $beganWithLink;

        return $choosesPassword || $address($get('email')) !== $address($person?->getAttribute('email'));
    }

    private static function isOwnAccount(?Model $person): bool
    {
        return $person instanceof Model && SuperAdminProtection::isOwnAccount(auth()->user(), $person);
    }

    /**
     * Roles can be chosen account-wide below, or per site here. Offered only when the
     * signed-in person can manage permissions on at least one site.
     *
     * @return list<Section>
     */
    private static function siteAccessSection(UserSchemaContextData $context): array
    {
        if ($context->operation !== 'create' || SiteAccessFields::siteOptions() === []) {
            return [];
        }

        return [
            Section::make(__('capell-admin::site_permissions.assignments'))
                ->description(__('capell-admin::site_permissions.create_section_description'))
                ->columnSpanFull()
                ->schema([
                    SiteAccessFields::repeater()->columnSpanFull(),
                    Text::make(fn (Get $get): string => (string) AccountWideRoles::notice(
                        AccountWideRoles::namesForRoleIds(array_values(array_filter((array) $get('roles')))),
                    ))
                        ->color('warning')
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => filled($get('site_access'))
                            && AccountWideRoles::namesForRoleIds(array_values(array_filter((array) $get('roles')))) !== []),
                ]),
        ];
    }

    /**
     * @return array<int, string> role id => one-line description
     */
    private static function roleDescriptions(): array
    {
        return Role::query()->pluck('name', 'id')
            ->map(fn (string $name): string => (string) RoleLabel::description($name))
            ->all();
    }

    private static function formModelHasColumn(Schema $schema, string $column): bool
    {
        $record = $schema->getRecord();
        $modelClass = $schema->getModel();
        $model = $record instanceof Model ? $record : (is_string($modelClass) && is_subclass_of($modelClass, Model::class) ? resolve($modelClass) : null);

        // Without a known model, keep the field as before.
        return ! $model instanceof Model
            || DatabaseSchema::connection($model->getConnectionName())->hasColumn($model->getTable(), $column);
    }

    private static function userModelSupportsMedia(): bool
    {
        $userModel = config('auth.providers.users.model');

        return is_string($userModel) && is_subclass_of($userModel, HasMedia::class);
    }

    /**
     * @return array<int, Component>
     */
    private static function adminLanguageField(Schema $form): array
    {
        $schema = resolve(RuntimeSchemaState::class);

        if (! $schema->hasTable('users') || ! $schema->hasColumn('users', 'preferred_admin_language_id')
            || ! self::formModelHasColumn($form, 'preferred_admin_language_id')) {
            return [];
        }

        return [
            Select::make('preferred_admin_language_id')
                ->label(__('capell-admin::form.preferred_admin_language'))
                ->helperText(__('capell-admin::form.preferred_admin_language_helper'))
                ->options(fn (): array => ListAdminLanguageOptionsAction::run()->all())
                // Like the user menu: with one admin language there is nothing to choose.
                ->visible(fn (): bool => ShouldOfferAdminLanguageChoiceAction::run())
                ->rules([
                    'nullable',
                    Rule::exists(TableName::resolve('languages'), 'id')->where('status', true),
                ])
                ->searchable()
                ->preload()
                ->nullable(),
        ];
    }

    /**
     * "Show developer tools" is a switch on the account, not a role. Only the super admin sees it,
     * and the save refuses anyone else, whatever the form sends.
     *
     * @return list<Toggle>
     */
    private static function developerToolsField(Schema $schema): array
    {
        if (! self::formModelHasColumn($schema, DeveloperTools::COLUMN)) {
            return [];
        }

        return [
            Toggle::make(DeveloperTools::COLUMN)
                ->label(__('capell-admin::form.show_developer_tools'))
                ->helperText(__('capell-admin::generic.show_developer_tools_info'))
                ->visible(fn (): bool => DeveloperTools::mayChange(auth()->user()))
                ->dehydrated(false)
                ->columnSpanFull()
                ->saveRelationshipsUsing(function (Model $record, mixed $state): void {
                    if (! DeveloperTools::mayChange(auth()->user())) {
                        return;
                    }

                    $record->forceFill([DeveloperTools::COLUMN => (bool) $state])->save();
                }),
        ];
    }

    private static function canManageRoles(): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (resolve(UserAccess::class)->isGlobalAdministrator($actor)) {
            return true;
        }

        return SiteAccess::forActor($actor)->isGlobal();
    }

    /** The list page's create modal runs the form as `createOption`. */
    private static function isCreating(string $operation): bool
    {
        return in_array($operation, ['create', 'createOption'], true);
    }
}
