<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Contracts\ProgressReporter;
use Closure;
use Override;

/** Sends the progress of a step to the installer that started this process. */
final readonly class InstallStepProcessReporter implements ProgressReporter
{
    /** @param Closure(InstallStepMessage): void $send */
    public function __construct(private Closure $send) {}

    #[Override]
    public function step(string $label): void
    {
        ($this->send)(new InstallStepMessage(InstallStepMessage::STEP, ['text' => $label]));
    }

    #[Override]
    public function report(string $line): void
    {
        ($this->send)(new InstallStepMessage(InstallStepMessage::REPORT, ['text' => $line]));
    }

    #[Override]
    public function error(string $line): void
    {
        ($this->send)(new InstallStepMessage(InstallStepMessage::ERROR, ['text' => $line]));
    }
}
