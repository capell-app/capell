<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Actions\RuntimeRefresh\RestartQueueWorkersAction;
use Capell\Core\Contracts\UpgradeReporter;
use Capell\Core\Contracts\UpgradeStepContract;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\UpgradePlanData;
use Capell\Core\Data\UpgradeRunOptions;
use Capell\Core\Data\VersionAudit;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Upgrade\UpgradeStage;
use Capell\Core\Enums\Upgrade\UpgradeStepStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\NullUpgradeReporter;
use Capell\Core\Support\Upgrade\UpgradeLockHolder;
use Capell\Core\Support\Upgrade\UpgradePipelineIo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

final class RunCapellUpgradeAction
{
    use AsFake;
    use AsObject;

    public const int UPGRADE_LOCK_SECONDS = 1500;

    public const int UPGRADE_LOCKED = 75;

    /** The stored event of a run that ended without recording versions. The version audit reads it. */
    public const string VERSION_LEDGER_SKIPPED = 'Version ledger phase skipped.';

    /** @param  int|null  $runId  the record of this upgrade in the history, where it has one */
    public function handle(UpgradeRunOptions $options, ?UpgradeReporter $reporter = null, ?int $runId = null): int
    {
        $io = new UpgradePipelineIo($reporter ?? new NullUpgradeReporter);

        // Held in the database, not the cache: an upgrade runs migrations, and two
        // at once against the same database is a corruption risk. A cache lock is
        // only global if the configured store is shared, which is not something
        // this code can assume.
        $lock = resolve(DatabaseUpgradeLock::class);
        $stopped = ClearStoppedUpgradeAction::run(ownRunId: $runId);
        $token = $lock->acquire(CacheEnum::UpgradeLock->value, self::UPGRADE_LOCK_SECONDS);

        if ($token === null) {
            $io->error($lock->holder(CacheEnum::UpgradeLock->value)?->message() ?? (string) __('capell-core::upgrade.lock.nameless'));

            return self::UPGRADE_LOCKED;
        }

        if ($stopped instanceof UpgradeLockHolder) {
            $io->warn($stopped->stoppedMessage());
        }

        try {
            return $this->runPipeline($options, $io);
        } finally {
            $lock->release(CacheEnum::UpgradeLock->value, $token);
        }
    }

    private function runPipeline(UpgradeRunOptions $options, UpgradePipelineIo $io): int
    {
        $this->printHeader($options, $io);

        $audit = AuditInstalledVersionsAction::run(ResolveInstalledComposerVersionsAction::run());
        if (! $this->validateAudit($audit, $options, $io)) {
            return Command::FAILURE;
        }

        if (! ReconcileEnabledPackageRequirementsAction::run($options, $io, validateOnly: true)) {
            return Command::FAILURE;
        }

        if (! $this->validateForcedStepIds($options->forceStepIds, $io)) {
            return Command::FAILURE;
        }

        // Workers keep the code they started with. One left from before the upgrade must not run old jobs on new data,
        // so each ends after its current job, and its process manager starts it again.
        if (! $options->dryRun) {
            $this->restartQueueWorkers($io, announce: true);
        }

        $doMigrations = ! $options->skipMigrations && ! $options->onlySteps;
        $doSteps = ! $options->skipSteps && ! $options->onlyMigrations;

        if ($doMigrations && ! $this->runMigrationPhase($options->dryRun, $io)) {
            $io->error('Migration phase failed.');

            return Command::FAILURE;
        }

        // Requirement install hooks need the upgraded schema. Enabling them
        // can also register upgrade steps that were absent at application boot.
        if (! ReconcileEnabledPackageRequirementsAction::run($options, $io)) {
            return Command::FAILURE;
        }

        $plan = BuildUpgradePlanAction::run(dryRun: $options->dryRun);

        $stepsDeclined = false;

        if ($doSteps && ! $this->runUpgradeStepsPhase($plan, $options, $io, $stepsDeclined)) {
            $io->error('One or more upgrade steps failed.');

            return Command::FAILURE;
        }

        $completeRun = ! $options->dryRun && ! $options->onlyMigrations && ! $options->onlySteps;

        if ($completeRun && ! $this->runUpgradeTasksPhase($plan, $io)) {
            $io->error('One or more upgrade tasks failed.');

            return Command::FAILURE;
        }

        if ($completeRun && ! $this->runPerPackageUpgradeCommandsPhase($io)) {
            $io->error('One or more per-package upgrade commands failed.');

            return Command::FAILURE;
        }

        $versionLedgerSkipReason = $this->versionLedgerSkipReason($options, $stepsDeclined);

        if ($versionLedgerSkipReason === null) {
            $this->recordVersions($plan, $options->dryRun, $io);

            if (! $options->dryRun) {
                RefreshRecordedExtensionVersionsAction::run();
            }
        } else {
            $this->skipVersionLedger($versionLedgerSkipReason, $io);
        }

        if (! $options->dryRun && ! $options->noClearCache && ! $this->cacheClearMenu($options, $io)) {
            $io->error('One or more cache clear commands failed.');

            return Command::FAILURE;
        }

        // Again at the end: a worker that came back during the upgrade started on settings and tables half changed.
        if (! $options->dryRun) {
            $this->restartQueueWorkers($io, announce: false);
        }

        $io->newLine();
        $io->stage(UpgradeStage::Complete, 'Upgrade pipeline completed.');
        $io->info($options->dryRun ? 'Dry run complete — no changes were made.' : 'Upgrade complete!');

        return Command::SUCCESS;
    }

    /**
     * The signal helps; it is not a step. A cache that cannot be written must
     * not stop an upgrade before it starts, nor fail one that has finished.
     */
    private function restartQueueWorkers(UpgradePipelineIo $io, bool $announce): void
    {
        try {
            RestartQueueWorkersAction::run();
        } catch (Throwable $throwable) {
            $io->warn('Queue workers could not be told to restart: ' . $throwable->getMessage() . ' Restart them yourself when the upgrade has ended.');

            return;
        }

        if ($announce) {
            $io->info('Queue workers were told to stop after their current job. Supervisor, systemd or Horizon starts them again with the new code; start a worker you run by hand again yourself.');
        }
    }

    private function printHeader(UpgradeRunOptions $options, UpgradePipelineIo $io): void
    {
        if ($options->dryRun) {
            $io->warn('=== DRY RUN — no changes will be made ===');
        }

        $io->info('Capell upgrade starting...');
        $io->newLine();
    }

    private function validateAudit(VersionAudit $audit, UpgradeRunOptions $options, UpgradePipelineIo $io): bool
    {
        if (! $audit->hasIssues()) {
            return true;
        }

        $io->line('<fg=blue;options=bold>Version audit</>');
        foreach ($audit->composerOnly as $package) {
            $io->line(sprintf('  <fg=yellow>+</> %s — new in Composer, no ledger row yet', $package));
        }

        foreach ($audit->ledgerOnly as $package) {
            $io->line(sprintf('  <fg=yellow>−</> %s — in ledger but no longer in Composer', $package));
        }

        foreach ($audit->downgrades as $package => $range) {
            $io->line(sprintf('  <fg=red>↓</> %s — downgrade (%s → %s)', $package, $range['from'], $range['to']));
        }

        $io->newLine();

        if ($audit->downgrades !== [] && ! $options->forceDowngrade && ! $options->dryRun) {
            $io->error('Downgrade detected. Re-run with --force-downgrade to proceed.');

            return false;
        }

        return true;
    }

    private function runMigrationPhase(bool $dryRun, UpgradePipelineIo $io): bool
    {
        $io->stage(UpgradeStage::Migrations, 'Migration phase started.');

        $lockFile = $this->migrationLockFile();

        try {
            throw_unless(flock($lockFile, LOCK_EX), RuntimeException::class, 'Could not lock Capell database migrations.');

            return $this->runLockedMigrationPhase($dryRun, $io);
        } finally {
            flock($lockFile, LOCK_UN);
            fclose($lockFile);
        }
    }

    private function runLockedMigrationPhase(bool $dryRun, UpgradePipelineIo $io): bool
    {
        $io->line('<fg=blue;options=bold>Phase 1: Migrations</>');
        $published = PublishPendingMigrationsAction::run(dryRun: $dryRun);
        $io->line(sprintf(
            '  Published schema=%s settings=%s',
            $published->schemaPublished ? 'yes' : 'no',
            $published->settingsPublished ? 'yes' : 'no',
        ));

        $schema = RunDatabaseMigrationsAction::run(dryRun: $dryRun);

        // Core's source migrations do not include the host copies just published
        // for installed packages. Run those before settings and upgrade steps.
        if ($schema->exitCode === Command::SUCCESS) {
            $schema = RunPublishedDatabaseMigrationsAction::run(dryRun: $dryRun);
        }

        $io->line(sprintf('  migrate exit=%d', $schema->exitCode));

        if (! $dryRun && (! $published->schemaPublished || ! $published->settingsPublished
            || $schema->exitCode !== Command::SUCCESS)) {
            $io->newLine();

            return false;
        }

        $settings = RunSettingsMigrationsAction::run(dryRun: $dryRun, includePublished: true);
        $io->line(sprintf('  settings:migrate exit=%d', $settings->exitCode));
        $io->newLine();

        if ($dryRun) {
            return true;
        }

        return $published->schemaPublished
            && $published->settingsPublished
            && $schema->exitCode === Command::SUCCESS
            && $settings->exitCode === Command::SUCCESS;
    }

    /**
     * @return resource
     */
    private function migrationLockFile()
    {
        $lockPath = storage_path('framework/cache/capell-database-migrations.lock');
        File::ensureDirectoryExists(dirname($lockPath));

        $lockFile = fopen($lockPath, 'c');

        throw_unless(is_resource($lockFile), RuntimeException::class, 'Could not open Capell database migration lock.');

        return $lockFile;
    }

    private function runUpgradeStepsPhase(
        UpgradePlanData $plan,
        UpgradeRunOptions $options,
        UpgradePipelineIo $io,
        bool &$stepsDeclined,
    ): bool {
        $stepsDeclined = false;

        $io->stage(UpgradeStage::UpgradeSteps, 'Upgrade steps phase started.');
        $io->line('<fg=blue;options=bold>Phase 2: Upgrade steps</>');

        $pending = $this->stepsForRun($plan, $options->forceStepIds);

        if ($pending === [] && $options->forceStepIds === []) {
            $io->line('  No pending upgrade steps.');
            $io->newLine();

            return true;
        }

        foreach ($pending as $step) {
            $io->line(sprintf('  <fg=yellow>→</> [%s] %s (priority %d)', $step->id(), $step->label(), $step->priority()));
        }

        if (! $options->dryRun && ! $options->force && $options->interactive
            && ! $io->confirm('Run the above upgrade steps?', default: true)) {
            $io->info('  Skipped by user.');
            $io->newLine();
            $stepsDeclined = true;

            return true;
        }

        $allPassed = true;

        foreach ($pending as $step) {
            $force = in_array($step->id(), $options->forceStepIds, true);
            $io->line(sprintf('  Running: %s', $step->label()));
            $result = RunUpgradeStepAction::run($step, $plan->context, force: $force);

            $this->showNotes($plan, $io);
            $status = UpgradeStepStatus::tryFrom($result->status);

            match ($status) {
                UpgradeStepStatus::Success => $io->line('    <fg=green>✓ Done</>'),
                UpgradeStepStatus::Skipped => $io->line(sprintf('    <fg=yellow>— Skipped</> (%s)', $result->output ?? '')),
                UpgradeStepStatus::DryRun => $io->line('    <fg=cyan>… Dry run (would execute)</>'),
                UpgradeStepStatus::Failed => $io->line(sprintf('    <fg=red>✗ Failed</> %s', $result->output ?? '')),
                default => $io->line(sprintf('    %s', $result->status)),
            };

            if ($status?->completedUpgradeRun() !== true) {
                $allPassed = false;
            }
        }

        $io->newLine();

        return $allPassed;
    }

    /**
     * @param  list<string>  $forcedIds
     * @return UpgradeStepContract[]
     */
    private function stepsForRun(UpgradePlanData $plan, array $forcedIds): array
    {
        if ($forcedIds === []) {
            return $plan->pendingSteps;
        }

        /** @var array<string, UpgradeStepContract> $steps */
        $steps = [];
        foreach ($plan->pendingSteps as $step) {
            $steps[$step->id()] = $step;
        }

        foreach (app()->tagged('capell.upgrade-steps') as $candidate) {
            if (! $candidate instanceof UpgradeStepContract) {
                continue;
            }

            if (! in_array($candidate->id(), $forcedIds, true)) {
                continue;
            }

            $steps[$candidate->id()] = $candidate;
        }

        return SortUpgradeStepsAction::run(array_values($steps));
    }

    /**
     * @param  list<string>  $forcedIds
     */
    private function validateForcedStepIds(array $forcedIds, UpgradePipelineIo $io): bool
    {
        if ($forcedIds === []) {
            return true;
        }

        /** @var array<string, true> $knownStepIds */
        $knownStepIds = [];

        foreach (app()->tagged('capell.upgrade-steps') as $candidate) {
            if (! $candidate instanceof UpgradeStepContract) {
                continue;
            }

            $knownStepIds[$candidate->id()] = true;
        }

        foreach ($forcedIds as $forcedId) {
            if (array_key_exists($forcedId, $knownStepIds)) {
                continue;
            }

            $io->error(sprintf('Unknown forced step id: %s', $forcedId));

            return false;
        }

        return true;
    }

    private function runUpgradeTasksPhase(UpgradePlanData $plan, UpgradePipelineIo $io): bool
    {
        $started = false;

        foreach (app()->tagged('capell.upgrade-tasks') as $task) {
            if (! $task instanceof UpgradeTaskContract) {
                continue;
            }

            if (! $started) {
                $io->stage(UpgradeStage::UpgradeTasks, 'Upgrade tasks phase started.');
                $io->line('<fg=blue;options=bold>Phase 3: Upgrade tasks</>');
                $started = true;
            }

            $io->line(sprintf('  Running: %s', $task->label()));

            try {
                $passed = $task->run($plan->context);
                $failure = '';
            } catch (Throwable $throwable) {
                $passed = false;
                $failure = $throwable->getMessage();
            }

            if (! $passed) {
                $io->error(trim(sprintf('  %s failed. %s', $task->label(), $failure)));
                $io->newLine();

                return false;
            }

            $this->showNotes($plan, $io);
            $io->line('    <fg=green>✓ Done</>');
        }

        if ($started) {
            $io->newLine();
        }

        return true;
    }

    private function showNotes(UpgradePlanData $plan, UpgradePipelineIo $io): void
    {
        foreach ($plan->context->takeNotes() as $note) {
            $io->line('    ' . $note);
        }
    }

    private function runPerPackageUpgradeCommandsPhase(UpgradePipelineIo $io): bool
    {
        $io->stage(UpgradeStage::LegacyPackageCommands, 'Legacy per-package command phase started.');
        $io->line('<fg=blue;options=bold>Phase 4: Per-package commands</>');

        $passed = true;

        CapellCore::getPackages()->each(function (PackageData $package) use (&$passed, $io): void {
            $command = $package->getUpgradeCommand();

            if (in_array($command, [null, '', '0'], true)) {
                return;
            }

            $io->warn(sprintf(
                'Package %s uses legacy manifest upgrade command "%s"; prefer a tagged UpgradeStepContract.',
                $package->name,
                $command,
            ));

            $commandName = str($command)->before(' ')->trim()->toString();

            if (! $io->commandExists($commandName)) {
                $io->warn(sprintf(
                    'Package %s legacy upgrade command "%s" is not registered; skipping.',
                    $package->name,
                    $commandName,
                ));

                return;
            }

            $io->line(sprintf('  Running %s (%s)', $package->name, $command));

            $exitCode = $io->callCommand($command);

            if ($exitCode !== Command::SUCCESS) {
                $io->error(sprintf('  %s failed with exit code %d', $command, $exitCode));
                $passed = false;
            }
        });

        $io->newLine();

        return $passed;
    }

    private function recordVersions(UpgradePlanData $plan, bool $dryRun, UpgradePipelineIo $io): void
    {
        $io->stage(UpgradeStage::VersionLedger, 'Version ledger phase started.');
        $io->line('<fg=blue;options=bold>Phase 5: Record versions</>');

        $composerVersions = $plan->context->composerVersions;

        if ($composerVersions === []) {
            $io->line('  No packages to record.');
            $io->newLine();

            return;
        }

        RecordVersionSnapshotAction::run($composerVersions, dryRun: $dryRun);

        foreach ($composerVersions as $package => $version) {
            $io->line(sprintf('  %s => %s%s', $package, $version, $dryRun ? ' [dry-run]' : ''));
        }

        $io->newLine();
    }

    private function versionLedgerSkipReason(UpgradeRunOptions $options, bool $stepsDeclined): ?string
    {
        if ($options->dryRun) {
            return null;
        }

        if ($stepsDeclined) {
            return 'Upgrade steps were declined; version ledger was not advanced.';
        }

        if ($options->skipMigrations || $options->skipSteps || $options->onlyMigrations || $options->onlySteps) {
            return 'Partial upgrade run; version ledger was not advanced.';
        }

        return null;
    }

    private function skipVersionLedger(string $reason, UpgradePipelineIo $io): void
    {
        $io->stage(UpgradeStage::VersionLedger, self::VERSION_LEDGER_SKIPPED);
        $io->line('<fg=blue;options=bold>Phase 5: Record versions</>');
        $io->line(sprintf('  %s', $reason));
        $io->newLine();
    }

    private function cacheClearMenu(UpgradeRunOptions $options, UpgradePipelineIo $io): bool
    {
        $io->stage(UpgradeStage::CacheClear, 'Cache clear phase started.');

        if ($options->caches !== []) {
            $selected = $options->caches;
        } elseif ($options->force) {
            $selected = ['all'];
        } else {
            $io->line('No cache selection provided; skipping cache clearing. Use --force to clear all caches or --caches=page,config,views to choose specific caches.');

            return true;
        }

        $passed = true;

        if (in_array('all', $selected, true)) {
            if ($this->shouldSkipOptimizeClear()) {
                $io->line('Skipped optimize:clear; capell.install.skip_optimize_clear is enabled');
            } else {
                $passed = $this->clearCache($io, 'optimize:clear');

                // optimize:clear runs clear-compiled, which deletes the runtime role's generated
                // packages and services manifests but keeps its providers manifest. Rebuild the
                // set, as the installer does, or the doctor reports an incomplete provider graph.
                $passed = $this->clearCache($io, 'capell:package-cache') && $passed;
            }

            return $passed;
        }

        if (in_array('page', $selected, true)) {
            if ($io->commandExists('capell:html-cache:clear')) {
                $passed = $this->clearCache($io, 'capell:html-cache:clear');
            } else {
                $io->line('Skipped capell:html-cache:clear; command is not available');
            }
        }

        if (in_array('config', $selected, true)) {
            $passed = $this->clearCache($io, 'config:clear') && $passed;
        }

        if (in_array('views', $selected, true)) {
            return $this->clearCache($io, 'view:clear') && $passed;
        }

        return $passed;
    }

    private function clearCache(UpgradePipelineIo $io, string $command): bool
    {
        $exitCode = $io->callCommand($command);

        if ($exitCode !== Command::SUCCESS) {
            $io->error(sprintf('%s failed with exit code %d.', $command, $exitCode));

            return false;
        }

        return true;
    }

    /**
     * Test harnesses opt out through configuration, because their cached package manifests are shared
     * across parallel tests; the decision never depends on where the application lives.
     */
    private function shouldSkipOptimizeClear(): bool
    {
        return (bool) config('capell.install.skip_optimize_clear', false);
    }
}
