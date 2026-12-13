<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        if (! $this->migrator->exists('admin.show_translation_completeness')) {
            $this->migrator->add('admin.show_translation_completeness', true);
        }
    }
};
