<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\SettingsPage as BaseSettingsPage;
use Override;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

abstract class AbstractAdminSettingsPage extends BaseSettingsPage
{
    use SavesAllOrNothing;

    /**
     * @return array<Action | ActionGroup>
     */
    #[Override]
    public function getFormActions(): array
    {
        if ($this->placesFormActionsAboveForm()) {
            return [];
        }

        return [
            $this->getSaveFormAction(),
        ];
    }

    /**
     * @return array<Action | ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        if (! $this->placesFormActionsAboveForm()) {
            return [];
        }

        return [
            $this->getSaveFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->save();
                }),
        ];
    }

    protected function placesFormActionsAboveForm(): bool
    {
        return CapellAdmin::settings()->form_action_position === AdminFormActionPositionEnum::AboveForm;
    }

    /** The settings already hold the new values, here and in their cache, and would be taken for saved. */
    protected function afterSaveUndone(): void
    {
        foreach (resolve(SettingsContainer::class)->getSettingClasses() as $settingsClass) {
            app()->forgetInstance($settingsClass);
        }

        foreach (resolve(SettingsCacheFactory::class)->all() as $cache) {
            if ($cache->isEnabled()) {
                $cache->clear();
            }
        }
    }
}
