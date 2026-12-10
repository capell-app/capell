<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        // Capell always serves its own 404 and maintenance pages; static generation was never read.
        foreach (['enable_static_generation', 'custom_error_page_enabled', 'custom_maintenance_page_enabled'] as $key) {
            $this->migrator->deleteIfExists('frontend.' . $key);
        }
    }
};
