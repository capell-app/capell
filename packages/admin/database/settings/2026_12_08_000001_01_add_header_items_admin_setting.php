<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        if (! $this->migrator->exists('admin.header_items')) {
            // Empty: every header item stays on until it is switched off.
            $this->migrator->add('admin.header_items', []);
        }
    }
};
