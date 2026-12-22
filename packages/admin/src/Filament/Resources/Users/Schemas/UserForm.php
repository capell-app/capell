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
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\SiteAccessFields;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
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

            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::AfterCredentials, $context),
        ];

        $roleFields = [
            ...$pipeline->userComponentsForHook($schema, UserSchemaHookEnum::BeforeRoles, $context),

            CheckboxList::make('roles')
                ->label(__('capell-admin::form.roles'))
                ->helperText(__('capell-admin::site_permissions.account_roles_help'))
                ->relationship(
                    name: 'roles',
                    titleAttribute: 'name',
                    modifyQueryUsing: fn (Builder $query): Builder => HiddenRoles::exclude($query)->orderBy('name'),
                )
                ->getOptionLabelFromRecordUsing(fn (Role $record): string => RoleLabel::label($record->name))
                ->descriptions(fn (): array => self::roleDescriptions())
                ->columns(['default' => 1, 'lg' => 2])
                ->gridDirection('row')
                ->live()
                ->visible(fn (): bool => self::canManageRoles())
                ->dehydrated(false)
                ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    $refusal = $record instanceof Model && $record->exists
                        ? SuperAdminProtection::roleChangeRefusal($record, is_array($value) ? array_values($value) : [])
                        : null;

                    if ($refusal !== null) {
                        $fail($refusal);
                    }
                })
                ->saveRelationshipsUsing(function (Model $record, mixed $state): void {
                    if (! self::canManageRoles() || ! method_exists($record, 'roles')) {
                        return;
                    }

                    // The form never shows the hidden roles, so it must not take them away either.
                    $roleIds = array_values(array_unique([...(is_array($state) ? array_values($state) : []), ...HiddenRoles::heldRoleIds($record)]));

                    // The form rule shows this in place; this stops any other caller.
                    $refusal = SuperAdminProtection::roleChangeRefusal($record, $roleIds);

                    throw_if($refusal !== null, ProtectedAccountException::class, $refusal);

                    $record->roles()->sync($roleIds);
                }),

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

            Section::make(__('capell-admin::form.roles'))
                ->description(__('capell-admin::generic.user_roles_description'))
                ->columns()
                ->columnSpanFull()
                ->schema($roleFields),

            ...self::siteAccessSection($context),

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
     * Roles can be chosen account-wide above, or per site here. Offered only when the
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
