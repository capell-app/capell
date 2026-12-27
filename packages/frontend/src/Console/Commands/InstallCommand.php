<?php

declare(strict_types=1);

namespace Capell\Frontend\Console\Commands;

use Capell\Core\Actions\Install\PublishVendorMigrationsAction;
use Capell\Core\Actions\PublishMigrationsAction;
use Capell\Core\Console\Commands\Concerns\CallsRequiredCommands;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Frontend\Actions\GenerateTailwindAssetsAction;
use Capell\Frontend\Actions\IntegrateViteInputsAction;
use Capell\Frontend\Actions\WriteViteInputManifestAction;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use CallsRequiredCommands;
    use DescribesCommandOptions;

    protected $hidden = true;

    protected $signature = 'capell:frontend-install {--dev : Run the Vite dev build instead of production build}';

    protected $description = 'Install the Capell Frontend package';

    public function __construct(private readonly MigrationFilesystemInterface $filesystem)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->writeCommandIntro('install Capell Frontend', $this->enabledOptionDetails([
            'dev' => 'development build mode',
        ]));

        $settings = __DIR__ . '/../../../database/settings';
        if (! $this->filesystem->isDir($settings)) {
            $this->error('Settings directory does not exist.');

            return Command::FAILURE;
        }

        // Every settings migration writes to the Spatie settings table. A Cloud build runs this
        // command alone, and its deploy then migrates an empty database before capell:install
        // would publish that table, so publish the table's migration alongside the settings ones.
        PublishVendorMigrationsAction::run(new NullProgressReporter, only: ['create_settings_table']);

        $publishResult = PublishMigrationsAction::run(
            type: 'settings',
            items: resolve(SettingsMigrationProviderInterface::class)->getSettingMigrations(),
            path: $settings,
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

        // Capell's own built files, in public/vendor/capell-frontend. No page renders without them.
        if (! $this->callRequired('vendor:publish', ['--tag' => 'capell-frontend-assets', '--force' => true])) {
            return self::FAILURE;
        }

        // The files an application builds its own front end from stay as they are until it asks for
        // Capell's with `capell:frontend-after-install`.
        if (InstallMode::isEmbedded()) {
            return self::SUCCESS;
        }

        if (! $this->callRequired('vendor:publish', ['--tag' => 'capell-frontend-publish', '--force' => true])) {
            return self::FAILURE;
        }

        $generatedAssets = GenerateTailwindAssetsAction::run();

        foreach ($generatedAssets as $result) {
            $this->line(sprintf('Generated Tailwind assets at: %s', $result['path']));
        }

        WriteViteInputManifestAction::run($generatedAssets);
        IntegrateViteInputsAction::run();

        $this->newLine();
        $this->info('Capell Frontend installed successfully.');

        return self::SUCCESS;
    }
}
