<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use Capell\Admin\Enums\AdminFormActionPositionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Settings\SettingsSaves;
use Capell\Admin\Support\Settings\StoredSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\SettingsPage as BaseSettingsPage;
use Illuminate\Support\Str;
use Override;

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

    /** Every stored setting: a page can save several groups, and a package can add its own. */
    protected function stored(): string
    {
        return StoredSettings::state();
    }

    protected function lockStored(): void
    {
        StoredSettings::lock();
    }

    protected function readStoredAgain(): void
    {
        StoredSettings::readAgain();
    }

    /** The settings already hold the new values, here and in their cache, and would be taken for saved. */
    protected function afterSaveUndone(): void
    {
        $this->readStoredAgain();
    }

    protected function lastNote(): int
    {
        return SettingsSaves::lastNote();
    }

    /**
     * @param  list<string>  $fields
     * @param  array{note: int, at: int}  $opened
     */
    protected function newerSaveOf(array $fields, string $stored, array $opened): ?NewerSave
    {
        return SettingsSaves::since($opened['note'], $this->settingsBehind($fields));
    }

    /**
     * @param  list<string>  $fields  such as "allowed_remote_image_domains.0"
     * @return list<string>
     */
    protected function settingsBehind(array $fields): array
    {
        /** @var class-string $settingsClass */
        $settingsClass = static::getSettings();

        return SettingsSaves::behind($settingsClass, array_map(static fn (string $field): string => Str::before($field, '.'), $fields));
    }
}
