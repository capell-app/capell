<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Upgrade\BuildUpgradeReadinessReportAction;
use Capell\Core\Actions\Upgrade\ClearStoppedUpgradeAction;
use Capell\Core\Actions\Upgrade\CreateUpgradeRunAction;
use Capell\Core\Actions\Upgrade\MarkUpgradeRunFinishedAction;
use Capell\Core\Actions\Upgrade\ReportCapellUpgradeDryRunAction;
use Capell\Core\Actions\Upgrade\RunCapellUpgradeAction;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Data\UpgradeRunOptions;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Upgrade\AggregateUpgradeReporter;
use Capell\Core\Support\Upgrade\ConsoleUpgradeReporter;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\DatabaseUpgradeReporter;
use Capell\Core\Support\Upgrade\UpgradeLockHolder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Schema;
use Throwable;

class UpgradeCommand extends Command
{
    use ConfirmableTrait;
    use DescribesCommandOptions;

    /** Set by a program that runs this command as one of its steps, and opens the site and says what comes next itself. */
    public const string STEP_OF_ANOTHER_PROGRAM = 'CAPELL_UPGRADE_IS_ONE_STEP';

    protected $description = 'Upgrade Capell: publish+run migrations, execute pending steps, record versions.';

    protected $signature = 'capell:upgrade
        {--dry-run : Show the plan without making any changes}
        {--strict : Fail a dry run when actionable findings are detected}
        {--force : Skip interactive confirmations}
        {--force-downgrade : Proceed even if Composer version is older than the ledger}
        {--no-clear-cache : Do not clear caches after upgrade}
        {--caches= : Comma-separated list of caches to clear (all, page, config, views)}
        {--skip-migrations : Do not publish or run migrations}
        {--skip-steps : Do not run upgrade steps}
        {--only-migrations : Run migration phase only}
        {--only-steps : Run upgrade steps phase only}
        {--force-step=* : Re-run a specific step id even if already applied}
        {--free-lock= : Only let go of the lock of an upgrade that was stopped on another server; the refusal names the id}';

    public function handle(): int
    {
        $lockToFree = $this->option('free-lock');

        if (is_string($lockToFree) && $lockToFree !== '') {
            return $this->freeLock($lockToFree);
        }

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
            $exitCode = RunCapellUpgradeAction::run($options, $reporter, $run instanceof UpgradeRun ? (int) $run->getKey() : null);
        } catch (Throwable $throwable) {
            if ($run instanceof UpgradeRun) {
                MarkUpgradeRunFinishedAction::run(
                    run: $run->refresh(),
                    status: UpgradeRunStatus::Failed,
                    message: $throwable->getMessage(),
                );
            }

            $this->sayWhetherTheSiteIsClosed(self::FAILURE);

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

        $this->sayWhetherTheSiteIsClosed($exitCode);

        return $exitCode;
    }

    private function freeLock(string $id): int
    {
        $freed = ClearStoppedUpgradeAction::run($id);

        if ($freed instanceof UpgradeLockHolder) {
            $this->info($freed->freedMessage());

            return self::SUCCESS;
        }

        $holder = resolve(DatabaseUpgradeLock::class)->holder(CacheEnum::UpgradeLock->value);

        if (! $holder instanceof UpgradeLockHolder) {
            $this->info((string) __('capell-core::upgrade.lock.free_nothing'));

            return self::SUCCESS;
        }

        if ($holder->id() !== $id) {
            $this->error((string) __('capell-core::upgrade.lock.free_other'));
        }

        $this->error($holder->message());

        return self::FAILURE;
    }

    /** This command did not close the site, so it does not open it either. Steps of the update can still be missing. */
    private function sayWhetherTheSiteIsClosed(int $exitCode): void
    {
        if (! app()->isDownForMaintenance() || getenv(self::STEP_OF_ANOTHER_PROGRAM) !== false) {
            return;
        }

        $this->newLine();
        $this->warn($exitCode === self::SUCCESS
            ? (string) __('capell-core::upgrade.site.still_closed')
            : (string) __('capell-core::upgrade.site.stays_closed'));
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
