<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        if (! $this->migrator->exists('admin.how_it_went_closed')) {
            $this->migrator->add('admin.how_it_went_closed', false);
        }
    }
};
