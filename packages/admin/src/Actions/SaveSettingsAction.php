<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BackedEnum;
use Capell\Admin\Support\Settings\SettingsSaves;
use Capell\Core\Contracts\SettingsContract;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelSettings\Settings;

/**
 * Stores what a settings form holds. Every settings form saves through here.
 *
 * A field with enum choices hands back the enum itself. A setting declared as an enum takes
 * it as it is; one declared as text or a number takes the enum's value, because PHP refuses
 * the object there.
 */
final class SaveSettingsAction
{
    use AsFake;
    use AsObject;

    /**
     * @template TSettings of Settings|SettingsContract
     *
     * @param  class-string<TSettings>  $settingsClass
     * @param  array<string, mixed>  $values
     * @return TSettings
     */
    public function handle(string $settingsClass, array $values): object
    {
        PersistMissingSettingsDefaultsAction::run($settingsClass);

        $settings = resolve($settingsClass);
        $config = $settings->settingsConfig();

        foreach ($values as $name => $value) {
            // A setting with a cast, such as one declared as an enum, turns its own value into something storable.
            if ($config->getCast($name) === null) {
                $values[$name] = $this->plainValue($value);
            }
        }

        $save = static function () use ($settings, $values): void {
            $settings->fill($values);
            $settings->save();
        };
        $settings instanceof Settings ? SettingsSaves::chosen($settings, $save) : $save();

        return $settings;
    }

    private function plainValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->plainValue(...), $value);
        }

        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
