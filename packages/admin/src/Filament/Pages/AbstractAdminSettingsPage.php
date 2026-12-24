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
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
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

    /** Every stored setting: a page can save several groups, and a package can add its own. */
    protected function stored(): string
    {
        $stored = [];

        foreach (resolve(SettingsContainer::class)->getSettingClasses() as $settingsClass) {
            $name = $settingsClass::repository() ?? config('settings.default_repository');
            $repository = SettingsRepositoryFactory::create($name);

            // The database is read once and not once for each group.
            $stored[$repository instanceof DatabaseSettingsRepository ? $name : $name . '.' . $settingsClass::group()] ??= $repository instanceof DatabaseSettingsRepository
                ? $repository->getBuilder()->toBase()->orderBy('group')->orderBy('name')->get(['group', 'name', 'payload'])->all()
                : $repository->getPropertiesInGroup($settingsClass::group());
        }

        ksort($stored);

        return hash('sha256', serialize($stored));
    }

    protected function lockStored(): void
    {
        $names = array_map(static fn (string $settingsClass): string => $settingsClass::repository() ?? config('settings.default_repository'), resolve(SettingsContainer::class)->getSettingClasses()->all());

        foreach (array_unique($names) as $name) {
            $repository = SettingsRepositoryFactory::create($name);

            if ($repository instanceof DatabaseSettingsRepository) {
                $repository->getBuilder()->toBase()->orderBy('group')->orderBy('name')->lockForUpdate()->get(['name']);
            }
        }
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
