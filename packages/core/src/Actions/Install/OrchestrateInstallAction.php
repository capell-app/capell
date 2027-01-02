<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\InstallOrchestrationHost;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\InstallOrchestrationData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InProcessInstallStepRunner;
use Capell\Core\Support\Install\InstallClosingWork;
use Capell\Core\Support\Install\InstallPlan;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class OrchestrateInstallAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RunInstallAction $runInstall,
        private readonly ClearCachesAction $clearCaches,
        private readonly InstallStepRunner $stepRunner = new InProcessInstallStepRunner,
    ) {}

    public function handle(
        InstallInputData $inputData,
        InstallOrchestrationData $orchestration,
        ProgressReporter $reporter,
        InstallOrchestrationHost $host,
    ): void {
        PreflightExtraPackagesAction::run($inputData->extraPackages, $reporter);
        if ($orchestration->outputPlan) {
            $host->outputPlan($inputData);
        }

        $host->prepareApplication($inputData, $reporter);
        /** @var list<string> $startedWith */
        $startedWith = CapellCore::getInstalledPackages()->keys()->all();

        $result = $orchestration->resumeCommand === null
            ? $this->runInstall->runWithResult($inputData, $reporter)
            : $this->runInstall->runWithResult($inputData, $reporter, $orchestration->resumeCommand, $orchestration->passwordOmitted);
        // Required packages and panel scaffolding can register patches only
        // during installation. Complete them before the final asset build.
        $host->prepareApplication($inputData, $reporter);
        $host->upgradeFilament();

        if ($orchestration->runNpmBuild) {
            try {
                $host->buildFrontendAssets();
            } catch (Throwable $failure) {
                ReportInstallFailureAction::run($inputData, $result->completedSteps, InstallPlan::STEP_REBUILD_RESOURCES, $reporter, frontendExpected: in_array('capell-app/frontend', [...$inputData->packages, ...$inputData->extraPackages], true));

                throw $failure;
            }

            $result = new InstallRunResultData(
                selectedPackages: $result->selectedPackages,
                completedSteps: array_values(array_unique([...$result->completedSteps, InstallPlan::STEP_REBUILD_RESOURCES])),
                doctorStatus: $result->doctorStatus,
                doctorWarnings: $result->doctorWarnings,
            );
        }

        $cachesToClear = in_array('all', $orchestration->cachesToClear, true)
            ? $orchestration->cachesToClear
            : array_values(array_unique([...$orchestration->cachesToClear, 'packages']));

        if ($this->stepRunner->close(InstallClosingWork::CACHES, $inputData, $reporter, ['caches' => $cachesToClear]) === null) {
            $this->clearCaches->handle($cachesToClear, $reporter);
        } else {
            if (ClearCachesAction::includePackages($cachesToClear)) {
                $this->stepRunner->close(InstallClosingWork::PACKAGE_LIST, $inputData, $reporter);
            }

            // The steps ran in processes of their own, so this one has not met the packages they added.
            StartPackagesInstalledElsewhereAction::run($startedWith, $reporter);
        }

        $host->reportManualChanges();
        $host->finalizeInstall($inputData, $result);
    }
}
