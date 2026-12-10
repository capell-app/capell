<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Console\Commands\Concerns\MigratesAdminSchema;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Core\Actions\Upgrade\RunDatabaseMigrationsAction;
use Filament\Facades\Filament;
use Illuminate\Console\Command;

class UpgradeCommand extends Command
{
    use MigratesAdminSchema;

    protected $description = 'Upgrade capell-admin';

    protected $hidden = true;

    protected $signature = 'capell:admin-upgrade';

    public function handle(): int
    {
        resolve(AdminRuntimeActivator::class)->activate();

        if (! $this->callRequired('vendor:publish', ['--tag' => 'capell-migrations'])) {
            return self::FAILURE;
        }

        $migrationResult = RunDatabaseMigrationsAction::run();

        if ($migrationResult->exitCode !== self::SUCCESS) {
            $this->error($migrationResult->output);
            $this->error(__('capell-core::message.required_command_failed', [
                'command' => 'database migrations',
                'exit_code' => $migrationResult->exitCode,
            ]));

            return self::FAILURE;
        }

        if (! $this->migrateAdminSchema()) {
            return self::FAILURE;
        }

        // New admin settings (for example a fresh toggle) are settings migrations, not schema ones.
        if (! $this->callRequired('capell:publish-migrations', [
            '--type' => 'settings',
            '--items' => CapellAdmin::getSettingMigrations(),
            '--path' => __DIR__ . '/../../../database/settings',
        ])) {
            return self::FAILURE;
        }

        if (! $this->callRequired('migrate', [
            '--path' => array_map(static fn (string $migration): string => database_path('settings/' . $migration . '.php'), CapellAdmin::getSettingMigrations()),
            '--realpath' => true,
            '--force' => true,
        ])) {
            return self::FAILURE;
        }

        $this->info('Refreshing permissions...');

        // See Capell\Admin\Console\Commands\SetupCommand::setupAuthentication()
        // — never let shield scaffold policy stubs into app/Policies on upgrade.
        config()->set('filament-shield.policies.generate', false);

        if (! $this->callRequired('shield:generate', [
            '--all' => true,
            '--ignore-existing-policies' => true,
            '--exclude' => [],
            '--option' => 'permissions',
            '--panel' => Filament::getCurrentOrDefaultPanel()?->getId(),
        ])) {
            return self::FAILURE;
        }

        SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

        if (! $this->callRequired('filament:clear-cached-components')) {
            return self::FAILURE;
        }

        if (! $this->callRequired('filament:cache-components')) {
            return self::FAILURE;
        }

        if (! $this->callRequired('filament:assets')) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Admin package upgraded successfully.');

        return Command::SUCCESS;
    }
}
