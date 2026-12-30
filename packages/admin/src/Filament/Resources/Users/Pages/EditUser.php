<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Users\Pages;

use Capell\Admin\Actions\Users\ResolveUserSchemaTypeAction;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\KeepsNewerSavesStepByStep;
use Capell\Admin\Filament\Resources\Users\Actions\GiveRoleTemplateAction;
use Capell\Admin\Filament\Resources\Users\Actions\GiveSiteAccessAction;
use Capell\Admin\Filament\Resources\Users\Actions\UserAccountActions;
use Capell\Admin\Filament\Resources\Users\Pages\Concerns\InteractsWithUserResourceBridges;
use Capell\Admin\Filament\Resources\Users\Schemas\UserForm;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;

class EditUser extends EditRecord
{
    use HasConfigurableFormActionPosition;
    use HasPrimaryHeaderAction;
    use InteractsWithUserResourceBridges;
    use KeepsNewerSavesStepByStep;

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
        $record = $this->recordModel();
        $roleNames = $this->resolveUserRoleNames($record);
        $formConfigurator = $resource::getFormConfigurator();

        /** @var class-string<UserForm> $formConfigurator */
        return $formConfigurator::configure($schema, UserSchemaContextData::forEdit(
            record: $record,
            roleNames: $roleNames,
            schemaType: ResolveUserSchemaTypeAction::run($roleNames),
            resourceName: 'users',
        ));
    }

    #[Override]
    protected function getAllRelationManagers(): array
    {
        $record = $this->recordModel();
        $roleNames = $this->resolveUserRoleNames($record);
        $context = UserSchemaContextData::forEdit(
            record: $record,
            roleNames: $roleNames,
            schemaType: ResolveUserSchemaTypeAction::run($roleNames),
            resourceName: 'users',
        );

        return resolve(AdminSchemaExtensionPipeline::class)
            ->userRelationManagers($record, parent::getAllRelationManagers(), $context);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->mutateUserDataBeforeSave($this->recordModel(), parent::mutateFormDataBeforeSave($data));
    }

    protected function afterSave(): void
    {
        $record = $this->recordModel();

        if ($record->wasChanged('password') && $record->is(auth()->user())) {
            AdminLoginLinks::forgetSessionBeganWithLink();
        }

        $this->afterUserSave($record);

        // A saved password is not saved a second time with the next change.
        $this->data['password'] = null;
        $this->data['password_confirmation'] = null;
        $this->data['current_password'] = null;
    }

    protected function getPositionedFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<int, Action>
     */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->save();
                }),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected function getBaseHeaderActions(): array
    {
        return [
            GiveRoleTemplateAction::make()->record($this->recordModel()),
            GiveSiteAccessAction::make($this->recordModel())->record($this->recordModel()),
            UserAccountActions::group()->record($this->recordModel()),
        ];
    }

    /** @return array<string, string|null> */
    protected function storedBehindEmptyFields(): array
    {
        $password = $this->recordModel()->getAttributes()['password'] ?? null;

        return ['password' => is_string($password) ? $password : null];
    }

    private function recordModel(): Model
    {
        if ($this->record instanceof Model) {
            return $this->record;
        }

        throw new LogicException('EditUser record has not been resolved.');
    }
}
