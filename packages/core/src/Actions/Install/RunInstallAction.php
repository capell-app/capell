<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Contracts\StepProgressReporter;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\InProcessInstallStepRunner;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

class RunInstallAction
{
    use AsFake;
    use AsObject;

    private ?InstallRunResultData $completedResult = null;

    private ?string $resumeCommand = null;

    private bool $passwordOmitted = false;

    private ?InstallStepRunner $stepRunner = null;

    public function handle(InstallInputData $inputData, ProgressReporter $reporter): void
    {
        $this->completedResult = null;
        // A new run owns the record of where it stops; an earlier run's record would name the wrong step.
        InstallRunState::clearStoppedStep();
        if ($inputData->freshInstall) {
            InstallRunState::startAgain($inputData->initialInstallation);
        }

        $reporter->step('Starting installation…');

        $state = new InstallRunState($inputData, $reporter, resumeCommand: $this->resumeCommand, passwordOmitted: $this->passwordOmitted);
        $runner = $this->stepRunner ?? new InProcessInstallStepRunner;
        $alreadyCompleted = InstallRunState::stepsAlreadyCompleted($inputData);
        $plan = InstallPlan::build($inputData);
        $completedSteps = [];

        if ($alreadyCompleted !== []) {
            $reporter->report(__('capell-core::install.recovery.goes_on', ['count' => count($alreadyCompleted)]));
        }

        while (($step = collect($plan)->first(fn (array $step): bool => ! in_array($step['key'], $completedSteps, true))) !== null) {
            if (in_array($step['key'], $alreadyCompleted, true)) {
                $completedSteps[] = $step['key'];

                continue;
            }

            if ($reporter instanceof StepProgressReporter) {
                $reporter->advance(count($completedSteps) + 1, count($plan), $step['label']);
            } else {
                $reporter->step(sprintf('[%d/%d] %s', count($completedSteps) + 1, count($plan), $step['label']));
            }

            try {
                $plan = $runner->run($step['key'], $state, $plan, $completedSteps);
            } catch (Throwable $failure) {
                ReportInstallFailureAction::run($inputData, $completedSteps, $step['key'], $reporter);

                throw $failure;
            }

            $completedSteps[] = $step['key'];
            InstallRunState::recordCompletedStep($step['key'], $inputData);
        }

        if ($reporter instanceof StepProgressReporter) {
            $reporter->finish();
        }

        $this->completedResult = BuildInstallRunResultAction::run($inputData, $completedSteps, $state->doctorWarnings);
    }

    public function runWithResult(InstallInputData $inputData, ProgressReporter $reporter, ?string $resumeCommand = null, bool $passwordOmitted = false): InstallRunResultData
    {
        $this->completedResult = null;
        $this->resumeCommand = $resumeCommand;
        $this->passwordOmitted = $passwordOmitted;
        $this->stepRunner = resolve(InstallStepRunner::class);
        try {
            $this->handle($inputData, $reporter);
        } finally {
            $this->resumeCommand = null;
            $this->passwordOmitted = false;
            $this->stepRunner = null;
        }

        // Existing custom handle implementations retain their result fallback.
        return $this->completedResult ?? BuildInstallRunResultAction::run($inputData);
    }
}
