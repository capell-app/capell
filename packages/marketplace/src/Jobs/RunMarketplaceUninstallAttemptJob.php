<?php

declare(strict_types=1);

namespace Capell\Marketplace\Jobs;

use Capell\Core\Actions\DeleteExtensionDataAction;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Exceptions\PackageUninstallRefusedException;
use Capell\Core\Facades\CapellCore;
use Capell\Marketplace\Actions\NotifyMarketplaceUninstallCompletedAction;
use Capell\Marketplace\Actions\RemoveMarketplaceComposerRequirementAction;
use Capell\Marketplace\Contracts\MarketplaceComposerRunner;
use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Capell\Marketplace\Data\MarketplaceUninstallOptionsData;
use Capell\Marketplace\Enums\MarketplaceInstallAttemptEventLevel;
use Capell\Marketplace\Enums\MarketplaceInstallFailureStage;
use Capell\Marketplace\Enums\MarketplaceInstallFailureType;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Support\MarketplaceOperationVocabulary;
use Capell\Marketplace\Support\MarketplaceUninstallProgress;
use Override;
use RuntimeException;
use Throwable;

/**
 * Take an installed extension off this site, on a worker rather than inside the
 * request that asked for it.
 *
 * The order is the mirror image of an install, and it has to be: the extension
 * tears itself down first, while its own code is still on disk and loadable,
 * and only then is the package removed. Running `composer remove` first would
 * delete the uninstall hook that was supposed to run and leave the extension's
 * tables, settings and registrations behind with nothing left that knows how to
 * clean them up.
 *
 * That ordering is also what makes a failed uninstall different from a failed
 * install. Restoring composer.json, composer.lock and vendor/ puts the *code*
 * back; it does not un-run a lifecycle hook, any more than it un-runs a
 * migration. So this job tracks whether the lifecycle already ran, and when it
 * did, the operator is told that the code came back and the extension's own
 * state did not, and what is left to do.
 *
 * Deleting the data only after Composer succeeded is not possible either: the
 * code that knows which data is the extension's own is part of the package
 * that Composer has just removed.
 */
final class RunMarketplaceUninstallAttemptJob extends AbstractMarketplaceOperationJob
{
    /** The single fact every claim below is measured against. It is written down as it happens. */
    private ?MarketplaceUninstallProgress $progress = null;

    // A job already queued before approval support deserialises with this default.
    private ?string $sealedRemovalApproval = null;

    private function tearDown(MarketplaceUninstallProgress $progress, PackageData $package, bool $deleteData): void
    {
        // Written down first: a worker that is killed in the middle cannot do it afterwards.
        $progress->start($package->name);

        try {
            UninstallPackageAction::run(
                $package,
                delete: false,
                deleteData: $deleteData,
                onDataDeletion: static fn (ExtensionDataDeletionEnum $outcome) => $progress->recordData($package->name, $outcome),
            );
        } catch (PackageUninstallRefusedException $exception) {
            $progress->forget($package->name);

            throw $exception;
        } catch (Throwable $throwable) {
            $progress->settle($package->name);

            throw $throwable;
        }

        $progress->settle($package->name);
    }

    /** @internal */
    public static function withRemovalApproval(int $installAttemptId, ?string $sealedRemovalApproval): self
    {
        $job = new self($installAttemptId);
        $job->sealedRemovalApproval = $sealedRemovalApproval;

        return $job;
    }

    #[Override]
    protected function progressTotal(): int
    {
        return 5;
    }

    #[Override]
    protected function stageProgress(MarketplaceInstallFailureStage $stage): int
    {
        return match ($stage) {
            MarketplaceInstallFailureStage::Preflight,
            MarketplaceInstallFailureStage::Queue => 0,
            MarketplaceInstallFailureStage::Lifecycle => 1,
            MarketplaceInstallFailureStage::Composer => 2,
            MarketplaceInstallFailureStage::Verification,
            MarketplaceInstallFailureStage::PackageDiscovery,
            MarketplaceInstallFailureStage::Migration => 3,
            MarketplaceInstallFailureStage::HealthCheck => 4,
            MarketplaceInstallFailureStage::Notification,
            MarketplaceInstallFailureStage::DeploymentHandoff => 5,
        };
    }

    #[Override]
    protected function requiresVerification(): bool
    {
        return false;
    }

    #[Override]
    protected function preparesBeforeComposer(): bool
    {
        return true;
    }

    /**
     * The extension's own uninstall, run before Composer touches anything.
     *
     * `delete: false` is not a downgrade of the operator's choice — it is where
     * the choice is honoured. Passing `delete: true` would have the core action
     * run its own `composer remove` inline, outside this job's snapshot,
     * timeout budget and rollback. The removal is a stage of its own here
     * precisely so that it gets all three.
     */
    #[Override]
    protected function prepareOperation(MarketplaceInstallAttempt $attempt): void
    {
        $options = $this->options($attempt);
        $this->progress = MarketplaceUninstallProgress::of($attempt);
        $installedSince = $this->progress->installedSince();

        // Its data is new, and nobody asked for that to go.
        if ($installedSince !== null) {
            throw new RuntimeException((string) __('capell-marketplace::marketplace.operations.uninstall_installed_since', ['package' => $installedSince]));
        }

        if (! $options->runLifecycle) {
            if ($options->deleteData) {
                $this->deleteRetainedData($attempt, $this->progress);
            }

            return;
        }

        $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Info, 'timeline_lifecycle_started', MarketplaceInstallFailureStage::Lifecycle, [
            'composer_name' => $attempt->composer_name,
            'delete_package' => $options->deletePackage,
            'delete_data' => $options->deleteData,
        ]);

        foreach ($this->packageNames($attempt) as $packageName) {
            if (! CapellCore::hasPackage($packageName)) {
                throw new RuntimeException(sprintf('Package [%s] is not known to Capell, so it cannot be uninstalled.', $packageName));
            }

            $this->tearDown($this->progress, CapellCore::getPackage($packageName), $options->deleteData);
        }

        $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Success, 'timeline_lifecycle_completed', MarketplaceInstallFailureStage::Lifecycle);
    }

    #[Override]
    protected function preparationOutlivesRollback(): bool
    {
        return $this->progress?->outlivesRollback() === true;
    }

    /**
     * An operator who kept the package files asked for no Composer run at all,
     * and that is a completed uninstall rather than a truncated one.
     */
    #[Override]
    protected function shouldSkipComposerStage(MarketplaceInstallAttempt $attempt): bool
    {
        return ! $this->options($attempt)->deletePackage;
    }

    #[Override]
    protected function composerSkippedTranslationKey(): string
    {
        return 'timeline_composer_skipped_package_retained';
    }

    /**
     * `composer remove`, gated exactly as the admin panel's in-request removal
     * was.
     *
     * Being on a worker is not an exemption. CAPELL_SERVER_SIDE_TOOLING gates
     * *unattended Composer writes an HTTP request set in motion*, and a queued
     * job is still one of those — the operator clicked a button and walked
     * away. Queueing it made the write survivable, not permitted.
     */
    #[Override]
    protected function runComposer(MarketplaceComposerRunner $composer, MarketplaceInstallAttempt $attempt): MarketplaceComposerResultData
    {
        unset($composer);

        $outputs = [];

        foreach ($this->packageNames($attempt) as $packageName) {
            $result = RemovePackageAction::run(
                $packageName,
                requiresServerSideTooling: true,
                timeoutSeconds: $this->scriptReplayBudgetSeconds(),
            );
            $outputs[] = $result['output'];
        }

        return new MarketplaceComposerResultData(
            exitCode: 0,
            output: implode(PHP_EOL, $outputs),
            errorOutput: '',
        );
    }

    /**
     * Put this node back in step with the vendor directory the removal just
     * changed.
     *
     * This is where the gap RemovePackageAction deliberately left open is
     * closed for the queued path. That action clears the two manifests that
     * would name a removed package's providers, but Composer ran with
     * --no-scripts, so the application's own post-autoload-dump chain never
     * replayed — and Capell cannot enumerate what that chain does, because it
     * belongs to a different repository. reloadPackageRegistry() replays it,
     * which is the same treatment an install gets and the only way an
     * application that republishes assets or rebuilds caches on that hook is
     * left consistent after a removal.
     */
    #[Override]
    protected function applyOperation(MarketplaceInstallAttempt $attempt): void
    {
        $options = $this->options($attempt);

        $this->reloadPackageRegistry();
        $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Success, 'timeline_registry_reloaded', MarketplaceInstallFailureStage::PackageDiscovery);

        if (! $options->deletePackage) {
            return;
        }

        // Recorded, not asserted. An install can safely demand that the
        // registry now contains the package, because discovery is additive and
        // an absent entry means the install did not work. The reverse is not
        // symmetric: the registry has no per-package deregistration, so a stale
        // entry surviving a genuinely successful removal is possible — and
        // turning that into a throw would roll back an uninstall that worked.
        // Whether the site still boots without the package is a real question,
        // and the health check below is what answers it.
        $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Success, 'timeline_package_removed', MarketplaceInstallFailureStage::PackageDiscovery, [
            'composer_name' => $attempt->composer_name,
        ]);
    }

    /**
     * @param  array{rolled_back: bool, failure_reason: string, timeline_context: array<string, mixed>}  $rollback
     */
    #[Override]
    protected function resolveFailureType(
        array $rollback,
        MarketplaceInstallFailureStage $stage,
    ): ?MarketplaceInstallFailureType {
        return match (true) {
            // A rollback that did not complete still outranks everything else:
            // the operator's next action is to put the release root back by hand.
            ! $rollback['rolled_back'] => MarketplaceInstallFailureType::RollbackFailed,
            // Then the lifecycle, because it is the part that is *not* coming
            // back with the code and the operator cannot discover it from the
            // error.
            $this->preparationOutlivesRollback() => MarketplaceInstallFailureType::LifecycleException,
            $stage === MarketplaceInstallFailureStage::HealthCheck => MarketplaceInstallFailureType::HealthCheckFailed,
            default => null,
        };
    }

    /**
     * Correct what the operator is told when the code went back and the
     * extension's own teardown could not.
     *
     * The base rollback speaks only about composer.json, composer.lock and
     * vendor/. After the uninstall lifecycle has run, that sentence on its own
     * reads as "everything is as it was" — and an operator who believes it will
     * leave a site whose package is present, whose extension row is gone, and
     * whose data may have been deleted on purpose.
     *
     * @param  array{rolled_back: bool, failure_reason: string, timeline_context: array<string, mixed>}  $rollback
     * @return array{rolled_back: bool, failure_reason: string, timeline_context: array<string, mixed>}
     */
    #[Override]
    protected function decorateRollbackOutcome(
        MarketplaceInstallAttempt $attempt,
        array $rollback,
        MarketplaceInstallFailureStage $stage,
    ): array {
        $progress = $this->progress;

        if (! $progress instanceof MarketplaceUninstallProgress || ! $progress->outlivesRollback()) {
            return $rollback;
        }

        $originalReason = is_string($rollback['timeline_context']['error'] ?? null)
            ? $rollback['timeline_context']['error']
            : $rollback['failure_reason'];

        // What is gone comes first: the lists that show this sentence cut it short.
        $reason = implode(' ', [
            $progress->whatHappened(),
            $rollback['rolled_back'] ? $progress->nextStep($originalReason) : trim($rollback['failure_reason'] . ' ' . $progress->keptDataWarning()),
        ]);

        $context = [
            ...$rollback['timeline_context'],
            'reason' => $reason,
            'error' => $originalReason,
            'lifecycle_retained' => $progress->changedAnExtension(),
            'deleted_data' => $progress->deletedSomeData(),
        ];

        // It says that the files were put back and the extension was not, which both have to be true.
        if ($rollback['rolled_back'] && $progress->changedAnExtension()) {
            $this->recordEvent(
                $attempt,
                MarketplaceInstallAttemptEventLevel::Error,
                'timeline_rollback_lifecycle_retained',
                $stage,
                $context,
            );
        }

        return [
            'rolled_back' => $rollback['rolled_back'],
            'failure_reason' => $reason,
            'timeline_context' => $context,
        ];
    }

    #[Override]
    protected function wasInterrupted(MarketplaceInstallAttempt $attempt): bool
    {
        // Passed over, it would stay on "running" for ever, or say "cancelled" and no more.
        return true;
    }

    #[Override]
    protected function interruptedReason(MarketplaceInstallAttempt $attempt, string $reason): string
    {
        if ($attempt->started_at === null) {
            return $reason;
        }

        $progress = MarketplaceUninstallProgress::of($attempt);

        return $this->sentences($progress->whatHappened(), (string) __('capell-marketplace::marketplace.operations.uninstall_interrupted', ['error' => $reason]), $progress->keptDataWarning());
    }

    #[Override]
    protected function cancelledBeforeComposerReason(MarketplaceInstallAttempt $attempt): string
    {
        $progress = MarketplaceUninstallProgress::of($attempt);

        return $this->sentences($progress->whatHappened(), (string) __('capell-marketplace::marketplace.operations.uninstall_cancelled'), $progress->keptDataWarning());
    }

    #[Override]
    protected function cancelledAfterComposerReason(MarketplaceInstallAttempt $attempt, ?string $rollbackError): string
    {
        $progress = MarketplaceUninstallProgress::of($attempt);

        return $this->sentences($progress->whatHappened(), $rollbackError === null
            ? MarketplaceOperationVocabulary::translate($attempt->operation, 'cancelled_after_composer')
            : (string) __('capell-marketplace::marketplace.operations.rollback_failed', [
                'error' => (string) __('capell-marketplace::marketplace.operations.timeline_cancelled_after_composer'),
                'rollback_error' => $rollbackError,
            ]), $progress->keptDataWarning());
    }

    /**
     * Nothing here may throw: the attempt is already Succeeded and
     * ALLOWED_TRANSITIONS has no way out of it, so an escaping throwable would
     * turn a completed uninstall into an illegal-transition crash the queue
     * then retries — against a package that is no longer installed.
     */
    #[Override]
    protected function announceSucceededAttempt(MarketplaceInstallAttempt $attempt): void
    {
        $runtimeNotice = $this->propagateRuntimeState($attempt);
        $requirementNotice = $this->removeDeploymentRequirement($attempt);
        $notice = implode(' ', array_filter([$runtimeNotice, $requirementNotice], static fn (?string $part): bool => is_string($part) && $part !== ''));

        try {
            NotifyMarketplaceUninstallCompletedAction::run($attempt->refresh(), $notice !== '' ? $notice : null);
            $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Success, 'timeline_notification_sent', MarketplaceInstallFailureStage::Notification);
        } catch (Throwable $throwable) {
            report($throwable);
            $this->recordEvent($attempt, MarketplaceInstallAttemptEventLevel::Warning, 'timeline_notification_failed', MarketplaceInstallFailureStage::Notification, [
                'reason' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * Have the deployment source drop the requirement this uninstall removed,
     * so the next deploy does not install the extension again.
     *
     * Runs only after the removal succeeded: asking earlier would take the
     * requirement out of the deployment source for an uninstall that might yet
     * roll back. Like everything in announceSucceededAttempt it must not throw,
     * so a publisher failure becomes a warning and a notice telling the person
     * what is left to do by hand.
     *
     * @return string|null What the person still has to do, for the notification.
     */
    private function removeDeploymentRequirement(MarketplaceInstallAttempt $attempt): ?string
    {
        if (! $this->options($attempt)->deletePackage) {
            return null;
        }

        $packageNames = $this->packageNames($attempt);

        try {
            $removal = RemoveMarketplaceComposerRequirementAction::run($attempt, $this->sealedRemovalApproval);
        } catch (Throwable $throwable) {
            report($throwable);
            $removal = ['status' => 'failed'];
        }

        if ($removal['status'] === 'not_needed') {
            return null;
        }

        $packages = implode(', ', $packageNames);
        [$level, $translationKey, $notice] = match ($removal['status']) {
            'published' => [MarketplaceInstallAttemptEventLevel::Success, 'timeline_requirement_removal_published', null],
            'unavailable' => [MarketplaceInstallAttemptEventLevel::Warning, 'timeline_requirement_removal_manual', (string) __('capell-marketplace::marketplace.uninstalls.requirement_removal_manual', ['packages' => $packages])],
            default => [MarketplaceInstallAttemptEventLevel::Warning, 'timeline_requirement_removal_failed', (string) __('capell-marketplace::marketplace.uninstalls.requirement_removal_failed', ['packages' => $packages])],
        };

        // Kept on the attempt the way an install keeps its handoff, so the
        // operations page shows the reference and, until someone resolves it,
        // lists an unavailable or failed removal as needing attention.
        $deployment = $notice === null
            ? $removal
            : [...$removal, 'failure_reason' => $notice, 'fallback' => 'manual_requirement_removal'];

        try {
            $attempt->refresh()->forceFill(['deployment' => $deployment])->save();
            $this->recordEvent($attempt, $level, $translationKey, MarketplaceInstallFailureStage::DeploymentHandoff, $removal);
        } catch (Throwable $throwable) {
            report($throwable);
        }

        return $notice;
    }

    private function sentences(string ...$sentences): string
    {
        return implode(' ', array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''));
    }

    /**
     * Delete the data of extensions that were uninstalled earlier.
     *
     * Before Composer, like every other uninstall: afterwards the class that
     * knows the data is gone, and nothing would be deleted without a word.
     */
    private function deleteRetainedData(MarketplaceInstallAttempt $attempt, MarketplaceUninstallProgress $progress): void
    {
        foreach ($this->packageNames($attempt) as $packageName) {
            if (! CapellCore::hasPackage($packageName)) {
                throw new RuntimeException(sprintf('Package [%s] is not known to Capell, so its data cannot be deleted.', $packageName));
            }

            DeleteExtensionDataAction::run(
                CapellCore::getPackage($packageName),
                static fn (ExtensionDataDeletionEnum $outcome) => $progress->recordData($packageName, $outcome),
            );
        }
    }

    private function options(MarketplaceInstallAttempt $attempt): MarketplaceUninstallOptionsData
    {
        return MarketplaceUninstallOptionsData::fromPayload($attempt->uninstall_options);
    }

    /** @return list<string> */
    private function packageNames(MarketplaceInstallAttempt $attempt): array
    {
        $packageNames = $this->options($attempt)->packageNames;

        return $packageNames !== [] ? $packageNames : [$attempt->composer_name];
    }
}
