<?php

declare(strict_types=1);

namespace Capell\Frontend\Console\Commands;

use Capell\Core\Actions\PublishMigrationsAction;
use Capell\Core\Actions\Upgrade\PublishPendingMigrationsAction;
use Capell\Core\Actions\Upgrade\RunDatabaseMigrationsAction;
use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Console\Commands\Concerns\CallsRequiredCommands;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class UpgradeCommand extends Command
{
    use CallsRequiredCommands;

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Upgrade capell-frontend';

    protected $hidden = true;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'capell:frontend-upgrade';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        try {
            if (resolve(StaticPageArtifactStore::class)->invalidateStaleLivewireExport()) {
                $this->warn(__('capell-frontend::messages.static_livewire_version_changed'));
            }
        } catch (RuntimeException $runtimeException) {
            $this->error($runtimeException->getMessage());

            return self::FAILURE;
        }

        // The same three steps as an update from the Marketplace: copy what installed packages bring, then run
        // core's own pending migrations, then the copies, which may build on core's.
        try {
            $published = PublishPendingMigrationsAction::run();
        } catch (RuntimeException $runtimeException) {
            $this->error($runtimeException->getMessage());

            return self::FAILURE;
        }

        if (! $published->schemaPublished || ! $published->settingsPublished) {
            $this->line($published->output);
            $this->error(__('capell-frontend::messages.frontend_migration_publish_failed'));

            return self::FAILURE;
        }

        // A bare migrate would run every registered migrator path, including sources of
        // packages that are not installed; run only the resolved pending host migrations.
        foreach ([RunDatabaseMigrationsAction::class, RunPublishedDatabaseMigrationsAction::class] as $migrationAction) {
            try {
                $schemaMigration = $migrationAction::run();
            } catch (Throwable $throwable) {
                // A migration that fails throws. Say which step stopped, not only what the database answered.
                report($throwable);
                $this->error(__('capell-frontend::messages.frontend_schema_migrations_failed'));
                $this->line($throwable->getMessage());

                return self::FAILURE;
            }

            $this->line($schemaMigration->output);

            if ($schemaMigration->exitCode !== self::SUCCESS) {
                $this->error(__('capell-frontend::messages.frontend_schema_migrations_failed'));

                return self::FAILURE;
            }
        }

        $settingsPath = __DIR__ . '/../../../database/settings';
        $publishResult = PublishMigrationsAction::run(
            type: 'settings',
            items: resolve(SettingsMigrationProviderInterface::class)->getSettingMigrations(),
            path: $settingsPath,
        );

        foreach ($publishResult->warnings as $warning) {
            $this->warn($warning);
        }

        foreach ($publishResult->errors as $error) {
            $this->error($error);
        }

        if (! $publishResult->successful()) {
            return self::FAILURE;
        }

        foreach ($publishResult->lines as $line) {
            $this->line($line);
        }

        $settingsMigrationExitCode = $this->call('migrate', [
            '--path' => 'database/settings',
            '--force' => true,
        ]);

        if ($settingsMigrationExitCode !== self::SUCCESS) {
            $this->error(__('capell-frontend::messages.frontend_settings_migrations_failed'));

            return self::FAILURE;
        }

        if (! $this->callRequired('vendor:publish', ['--tag' => 'capell-frontend-assets', '--force' => true])) {
            return self::FAILURE;
        }

        // Without --force, config files the host already has are kept and only missing ones are published.
        if (! $this->callRequired('vendor:publish', ['--tag' => 'capell-frontend-publish'])) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Capell Frontend upgraded successfully.');

        return Command::SUCCESS;
    }
}
