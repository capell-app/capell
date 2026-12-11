<?php

declare(strict_types=1);

namespace Capell\Frontend\Settings;

use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;

class FrontendSettingsMigrationProvider implements SettingsMigrationProviderInterface
{
    public function getSettingMigrations(): array
    {
        return [
            '2026_05_10_190835_01_create_frontend_settings',
            '2026_07_29_000001_add_scheduled_publication_invalidation_checkpoint',
            '2026_08_03_000001_add_visitor_language_detection',
            '2026_12_10_000001_delete_single_value_frontend_settings',
        ];
    }

    public function migrations(): array
    {
        return $this->getSettingMigrations();
    }
}
