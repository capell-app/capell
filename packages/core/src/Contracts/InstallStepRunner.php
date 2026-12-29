<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\InstallRunState;

/**
 * Runs the steps of an installation one after another.
 */
interface InstallStepRunner
{
    /**
     * @param  array<int, array{key: string, label: string}>  $plan
     * @param  list<string>  $completedSteps
     * @return array<int, array{key: string, label: string}> the plan as it stands after this step
     */
    public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array;

    /**
     * Work after the last step that needs the packages the steps added.
     *
     * @param  array<string, mixed>  $options
     * @return list<string>|null changes a person has to make by hand, or null when the calling process holds the packages itself and does the work
     */
    public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): ?array;
}
