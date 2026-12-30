<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Actions\SaveSettingsAction;
use Capell\Admin\Filament\Actions\Concerns\KeepsNewerSavesInWindow;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Settings\SettingsSaves;
use Capell\Admin\Support\Settings\StoredSettings;
use Closure;
use Filament\Actions\Action;
use Illuminate\Support\Str;
use Override;

/** A window with the settings of one group. */
final class EditSettingsAction extends Action
{
    use KeepsNewerSavesInWindow;

    private ?Closure $settingsClass = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNewerSaves();
        $this->fillForm(static function (self $action): array {
            $settingsClass = $action->getSettingsClass();

            return $settingsClass === null ? [] : resolve($settingsClass)->toArray();
        });
        $this->action(static function (self $action, array $data): void {
            $settingsClass = $action->getSettingsClass();

            if ($settingsClass !== null) {
                SaveSettingsAction::run($settingsClass, $data);
                $action->success();
            }
        });
    }

    /** @param  Closure  $settingsClass  gives the class of the settings, or null; given what every closure of an action is */
    public function settingsClass(Closure $settingsClass): static
    {
        $this->settingsClass = $settingsClass;

        return $this;
    }

    /** @return class-string|null */
    public function getSettingsClass(): ?string
    {
        return $this->evaluate($this->settingsClass);
    }

    protected function stored(): ?string
    {
        return $this->getSettingsClass() === null ? null : StoredSettings::state();
    }

    protected function lockStored(): void
    {
        StoredSettings::lock();
    }

    protected function readStoredAgain(): void
    {
        StoredSettings::readAgain();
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
        $settingsClass = $this->getSettingsClass();
        $settings = array_map(static fn (string $field): string => Str::before($field, '.'), $fields);

        return $settingsClass === null ? null : SettingsSaves::since($opened['note'], SettingsSaves::behind($settingsClass, $settings));
    }
}
