<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        if (! $this->migrator->exists('admin.check_for_updates')) {
            $this->migrator->add('admin.check_for_updates', false);
        }
    }
};
