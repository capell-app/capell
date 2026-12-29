<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\FreshProcessInstallStepRunner;
use Capell\Core\Support\Install\InProcessInstallStepRunner;
use Capell\Core\Support\Install\InstallClosingWork;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepMessage;
use Capell\Core\Support\Install\InstallStepProcessReporter;
use Capell\Core\Support\Install\OutOfMemoryAdvice;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** One step of `capell:install`, in a process of its own. The installer starts it and reads what it prints. */
final class InstallStepCommand extends Command
{
    /** @var string */
    protected $signature = FreshProcessInstallStepRunner::COMMAND . ' {step : Key of the step in the install plan}';

    /** @var string */
    protected $description = 'Run one step of capell:install. The installer starts this itself.';

    protected $hidden = true;

    public function handle(InProcessInstallStepRunner $runner): int
    {
        $request = json_decode((string) stream_get_contents(STDIN), true);

        if (! is_array($request) || ! is_array($request['input'] ?? null)) {
            $this->error((string) __('capell-core::install.step_not_for_people'));

            return self::FAILURE;
        }

        $send = function (InstallStepMessage $message): void {
            $this->output->writeln($message->toLine(), OutputInterface::OUTPUT_RAW);
        };
        // PHP may write its errors to a file, where the installer would not see why this step ended.
        OutOfMemoryAdvice::arm(null);
        $step = (string) $this->argument('step');
        $input = InstallInputData::from($request['input']);
        $reporter = new InstallStepProcessReporter($send);
        $state = new InstallRunState(
            $input,
            $reporter,
            resolvedUserId: is_int($request['resolvedUserId'] ?? null) ? $request['resolvedUserId'] : null,
            resumeCommand: is_string($request['resumeCommand'] ?? null) ? $request['resumeCommand'] : null,
            passwordOmitted: ($request['passwordOmitted'] ?? false) === true,
            stepsHaveOwnProcess: true,
        );

        try {
            if (InstallClosingWork::includes($step)) {
                $changes = resolve(InstallClosingWork::class)->run($step, $input, $reporter, is_array($request['options'] ?? null) ? $request['options'] : []);
                $send(new InstallStepMessage(InstallStepMessage::FINISHED, ['manualChanges' => $changes]));

                return self::SUCCESS;
            }

            /** @var array<int, array{key: string, label: string}> $plan */
            $plan = is_array($request['plan'] ?? null) ? $request['plan'] : [];
            /** @var list<string> $completedSteps */
            $completedSteps = is_array($request['completedSteps'] ?? null) ? $request['completedSteps'] : [];
            $plan = $runner->run($step, $state, $plan, $completedSteps);
        } catch (Throwable $throwable) {
            report($throwable);
            $send(new InstallStepMessage(InstallStepMessage::FAILED, ['text' => trim($throwable->getMessage()) !== ''
                ? $throwable->getMessage()
                : (string) __('capell-core::install.failure.no_detail', ['exception' => $throwable::class])]));

            return self::FAILURE;
        }

        $send(new InstallStepMessage(InstallStepMessage::FINISHED, [
            'plan' => $plan,
            'resolvedUserId' => $state->resolvedUserId(),
            'doctorWarnings' => $state->doctorWarnings,
        ]));

        return self::SUCCESS;
    }
}
