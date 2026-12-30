<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Settings;

use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

/** Every stored setting together: a form can save several groups, and a package can add its own. */
final class StoredSettings
{
    public static function state(): string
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

    /** Whoever saves a setting now waits until the save that is open here has ended. */
    public static function lock(): void
    {
        $names = array_map(static fn (string $settingsClass): string => $settingsClass::repository() ?? config('settings.default_repository'), resolve(SettingsContainer::class)->getSettingClasses()->all());

        foreach (array_unique($names) as $name) {
            $repository = SettingsRepositoryFactory::create($name);

            if ($repository instanceof DatabaseSettingsRepository) {
                $repository->getBuilder()->toBase()->orderBy('group')->orderBy('name')->lockForUpdate()->get(['name']);
            }
        }
    }

    /** The settings in hand, and those in their cache, can hold other values than the database. */
    public static function readAgain(): void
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
