<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Override;

/** Runs every step in the calling process: a queue worker, a test, or a database only this process can see. */
final class InProcessInstallStepRunner implements InstallStepRunner
{
    #[Override]
    public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array
    {
        resolve(InstallStepExecutor::class)->execute($stepKey, $state);

        return InstallPlan::shouldRefreshPackageStepsAfter($stepKey, $state->inputData)
            ? InstallPlan::refreshPackageSteps($state->inputData, $plan, [...$completedSteps, $stepKey])
            : $plan;
    }

    #[Override]
    public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): ?array
    {
        return null;
    }
}
