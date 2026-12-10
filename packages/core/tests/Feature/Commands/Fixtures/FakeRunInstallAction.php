<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Feature\Commands\Fixtures;

use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Closure;
use Override;
use Throwable;

/**
 * Test double for RunInstallAction that captures received input.
 */
class FakeRunInstallAction extends RunInstallAction
{
    public InstallInputData $capturedInput;

    public int $callCount = 0;

    public ?Throwable $throwable = null;

    public ?Closure $during = null;

    public ?InstallRunResultData $result = null;

    #[Override]
    public function handle(InstallInputData $inputData, ProgressReporter $reporter): void
    {
        $this->capturedInput = $inputData;
        $this->callCount++;

        if ($this->throwable instanceof Throwable) {
            throw $this->throwable;
        }

        if ($this->during instanceof Closure) {
            ($this->during)();
        }
    }

    #[Override]
    public function runWithResult(InstallInputData $inputData, ProgressReporter $reporter, ?string $resumeCommand = null, bool $passwordOmitted = false): InstallRunResultData
    {
        $result = parent::runWithResult($inputData, $reporter, $resumeCommand, $passwordOmitted);

        return $this->result ?? $result;
    }
}
