<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Actions\Upgrade\BuildUpgradeReadinessReportAction;
use Capell\Core\Actions\Upgrade\CreateUpgradeRunAction;
use Capell\Core\Actions\Upgrade\MarkUpgradeRunFinishedAction;
use Capell\Core\Actions\Upgrade\ReportCapellUpgradeDryRunAction;
use Capell\Core\Actions\Upgrade\RunCapellUpgradeAction;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Data\UpgradeRunOptions;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Upgrade\AggregateUpgradeReporter;
use Capell\Core\Support\Upgrade\ConsoleUpgradeReporter;
use Capell\Core\Support\Upgrade\DatabaseUpgradeReporter;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Schema;

use function Laravel\Prompts\confirm;

use Throwable;

class UpgradeCommand extends Command
{
    use ConfirmableTrait;
    use DescribesCommandOptions;

    private const string INSTALLER_PACKAGE = 'capell-app/installer';

    protected $description = 'Upgrade Capell: publish+run migrations, execute pending steps, record versions.';

    protected $signature = 'capell:upgrade
        {--dry-run : Show the plan without making any changes}
        {--strict : Fail a dry run when actionable findings are detected}
        {--force : Skip interactive confirmations, including the installer removal prompt}
        {--force-downgrade : Proceed even if Composer version is older than the ledger}
        {--no-clear-cache : Do not clear caches after upgrade}
        {--caches= : Comma-separated list of caches to clear (all, page, config, views)}
        {--skip-migrations : Do not publish or run migrations}
        {--skip-steps : Do not run upgrade steps}
        {--only-migrations : Run migration phase only}
        {--only-steps : Run upgrade steps phase only}
        {--force-step=* : Re-run a specific step id even if already applied}
        {--remove-installer : Remove capell-app/installer after a successful upgrade}';

    public function handle(): int
    {
        $this->writeCommandIntro('upgrade Capell', $this->upgradeIntroDetails());

        $options = $this->upgradeRunOptions();
        $consoleReporter = new ConsoleUpgradeReporter($this);

        if ($options->dryRun) {
            return ReportCapellUpgradeDryRunAction::run($consoleReporter, (bool) $this->option('strict'));
        }

        if ($this->option('strict')) {
            $this->error('--strict requires --dry-run.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $run = $this->createDurableRun($options);
        $reporter = $run instanceof UpgradeRun
            ? new AggregateUpgradeReporter($consoleReporter, new DatabaseUpgradeReporter($run))
            : $consoleReporter;

        try {
            $exitCode = RunCapellUpgradeAction::run($options, $reporter);
        } catch (Throwable $throwable) {
            if ($run instanceof UpgradeRun) {
                MarkUpgradeRunFinishedAction::run(
                    run: $run->refresh(),
                    status: UpgradeRunStatus::Failed,
                    message: $throwable->getMessage(),
                );
            }

            throw $throwable;
        }

        if ($run instanceof UpgradeRun) {
            MarkUpgradeRunFinishedAction::run(
                run: $run->refresh(),
                status: $exitCode === self::SUCCESS ? UpgradeRunStatus::Succeeded : UpgradeRunStatus::Failed,
                message: $exitCode === self::SUCCESS
                    ? 'Capell upgrade completed successfully.'
                    : sprintf('Capell upgrade failed with exit code %d.', $exitCode),
            );
        }

        if ($exitCode === self::SUCCESS) {
            $this->offerInstallerRemoval();
        }

        return $exitCode;
    }

    /** The installer can rerun setup over a live site, so every successful upgrade asks to remove it. */
    private function offerInstallerRemoval(): void
    {
        if (config('capell.install.skip_installer_removal_offer', false) === true || ! CapellCore::hasPackage(self::INSTALLER_PACKAGE)) {
            return;
        }

        $removeInstaller = (bool) $this->option('remove-installer')
            || ($this->input->isInteractive() && ! $this->option('force') && confirm(
                label: (string) __('capell-core::upgrade.remove_installer_label'),
                default: true,
                hint: (string) __('capell-core::upgrade.remove_installer_hint'),
            ));

        if (! $removeInstaller) {
            $this->warn((string) __('capell-core::upgrade.installer_still_present', ['command' => 'composer remove ' . self::INSTALLER_PACKAGE]));

            return;
        }

        try {
            RemovePackageAction::run(self::INSTALLER_PACKAGE);
            $this->info((string) __('capell-core::upgrade.installer_removed'));
        } catch (Throwable $throwable) {
            // The upgrade itself succeeded; a failed clean-up must not turn it into a failure.
            $this->error((string) __('capell-core::upgrade.installer_removal_failed', ['command' => 'composer remove ' . self::INSTALLER_PACKAGE]));
            $this->line($throwable->getMessage());
        }
    }

    /**
     * @return array<int, string>
     */
    private function upgradeIntroDetails(): array
    {
        $details = $this->enabledOptionDetails([
            'dry-run' => 'a dry run',
            'force' => 'confirmation skipped',
            'force-downgrade' => 'downgrade protection bypassed',
            'no-clear-cache' => 'cache clearing skipped',
            'skip-migrations' => 'migrations skipped',
            'skip-steps' => 'upgrade steps skipped',
            'only-migrations' => 'migrations only',
            'only-steps' => 'upgrade steps only',
        ]);

        if ($this->option('caches')) {
            $details[] = 'selected caches';
        }

        if ($this->option('force-step') !== []) {
            $details[] = 'forced upgrade steps';
        }

        return $details;
    }

    private function upgradeRunOptions(): UpgradeRunOptions
    {
        return new UpgradeRunOptions(
            dryRun: (bool) $this->option('dry-run'),
            force: (bool) $this->option('force'),
            forceDowngrade: (bool) $this->option('force-downgrade'),
            noClearCache: (bool) $this->option('no-clear-cache'),
            skipMigrations: (bool) $this->option('skip-migrations'),
            skipSteps: (bool) $this->option('skip-steps'),
            onlyMigrations: (bool) $this->option('only-migrations'),
            onlySteps: (bool) $this->option('only-steps'),
            caches: $this->selectedCaches(),
            forceStepIds: array_values(array_filter($this->option('force-step'), is_string(...))),
            interactive: $this->input->isInteractive(),
        );
    }

    private function createDurableRun(UpgradeRunOptions $options): ?UpgradeRun
    {
        if (! Schema::hasTable(TableName::resolve('capell_upgrade_runs')) || ! Schema::hasTable(TableName::resolve('capell_upgrade_run_events'))) {
            return null;
        }

        return CreateUpgradeRunAction::run(
            options: $options,
            readiness: BuildUpgradeReadinessReportAction::run(),
            status: UpgradeRunStatus::Running,
            manualCommands: [
                'php artisan capell:upgrade --force --no-clear-cache --dry-run',
                'php artisan capell:upgrade --force --no-clear-cache',
            ],
            userId: null,
        );
    }

    /**
     * @return list<string>
     */
    private function selectedCaches(): array
    {
        $cachesOption = $this->option('caches');

        if (! is_string($cachesOption) || $cachesOption === '') {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $cachesOption))));
    }
}
