<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Pages;

use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Actions\Users\GrantUserSiteAccessAction;
use Capell\Admin\Actions\Users\ResolveUserSchemaTypeAction;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Resources\Users\Pages\Concerns\InteractsWithUserResourceBridges;
use Capell\Admin\Filament\Resources\Users\Schemas\UserForm;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Validation\ValidationException;
use Override;

class CreateUser extends CreateRecord
{
    use HasConfigurableFormActionPosition;
    use InteractsWithUserResourceBridges;

    /** @return class-string<UserResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<UserResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::User);

        return $resource;
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        $resource = static::getResource();
        $roleNames = [];
        $formConfigurator = $resource::getFormConfigurator();

        /** @var class-string<UserForm> $formConfigurator */
        return $formConfigurator::configure($schema, UserSchemaContextData::forCreate(
            roleNames: $roleNames,
            schemaType: ResolveUserSchemaTypeAction::run($roleNames),
            resourceName: 'users',
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->mutateUserDataBeforeCreate(parent::mutateFormDataBeforeCreate($data));
    }

    protected function afterCreate(): void
    {
        $record = $this->record;

        if (! $record instanceof Model) {
            return;
        }

        GrantPanelAccessAction::run($record);
        $this->afterUserCreate($record);
        $this->grantChosenSiteAccess($record);
    }

    protected function getPositionedFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
            $this->getCreateAnotherFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<int, Action>
     */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getCreateFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->create();
                }),
            $this->getCreateAnotherFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /** The person already exists by now, so a refused site is reported rather than undoing the account. */
    private function grantChosenSiteAccess(Model $record): void
    {
        $actor = auth()->user();
        $state = $this->form->getRawState();
        $chosen = is_array($state) ? ($state['site_access'] ?? []) : [];

        if (! $actor instanceof User || ! $record instanceof User || ! is_array($chosen) || $chosen === []) {
            return;
        }

        try {
            /** @var array<int, array{site_id: int|string, role_ids: array<int, int|string>}> $grants */
            $grants = array_values($chosen);
            GrantUserSiteAccessAction::run($actor, $record, $grants);
        } catch (AuthorizationException|ValidationException $exception) {
            Notification::make()
                ->warning()
                ->persistent()
                ->title((string) __('capell-admin::site_permissions.access_failed_title'))
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode(' ') : (string) __('capell-admin::site_permissions.user_not_available'))
                ->send();
        }
    }
}
