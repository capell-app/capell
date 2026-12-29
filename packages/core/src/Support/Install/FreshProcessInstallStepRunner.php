<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Exceptions\InstallOutOfMemoryException;
use Capell\Core\Exceptions\InstallStepCutOffException;
use Capell\Core\Exceptions\InstallStepFailedException;
use Capell\Core\Support\Composer\ComposerProcessEnvironment;
use Capell\Core\Support\Process\ArtisanProcessEnvironment;
use Capell\Core\Support\Process\PhpMemoryLimit;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Override;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs each step in a PHP process of its own. The code a step loads goes when the step ends, so an
 * installation needs the memory of its largest step and not of all of them together, and every step
 * starts with the packages the one before it left on disk.
 */
final class FreshProcessInstallStepRunner implements InstallStepRunner
{
    public const string COMMAND = 'capell:install-step';

    private const int OUTPUT_TAIL_BYTES = 4096;

    public function __construct(
        private readonly ProcessFactoryInterface $processFactory,
        private readonly RuntimeBinaryResolver $binaryResolver,
    ) {}

    /** A new process has to find the application, and a database that does not live in this one's memory. */
    public static function isPossible(): bool
    {
        $connection = config('database.default');
        $database = is_string($connection) ? config('database.connections.' . $connection . '.database') : null;

        return is_file(base_path('artisan'))
            && (! is_string($database) || ! str_contains($database, ':memory:') && ! str_contains($database, 'mode=memory'));
    }

    #[Override]
    public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array
    {
        try {
            $outcome = $this->perform($stepKey, InstallPlan::labelForStep($plan, $stepKey), $state->inputData, $state->reporter, [
                'plan' => $plan,
                'completedSteps' => $completedSteps,
                'resolvedUserId' => $state->resolvedUserId(),
                'resumeCommand' => $state->resumeCommand,
                'passwordOmitted' => $state->passwordOmitted,
            ]);
        } catch (InstallStepCutOffException|InstallOutOfMemoryException $exception) {
            // Nobody else noted where the installation stopped.
            $this->noteWhereItStopped($stepKey, $state);

            throw $exception;
        }

        return $this->accept($outcome, $state, $plan);
    }

    #[Override]
    public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): array
    {
        $label = InstallClosingWork::label($work);
        $changes = $this->perform($work, $label, $inputData, $reporter, ['options' => $options])->data['manualChanges'] ?? null;

        return is_array($changes) ? array_values(array_filter($changes, is_string(...))) : [];
    }

    /** @param array<string, mixed> $request */
    private function perform(string $step, string $label, InstallInputData $inputData, ProgressReporter $reporter, array $request): InstallStepMessage
    {
        $outcome = null;
        $ranOut = false;
        $tail = '';
        $receive = static function (string $line) use ($reporter, &$outcome, &$ranOut, &$tail): void {
            $message = InstallStepMessage::parse($line);
            $text = $message instanceof InstallStepMessage ? $message->text() : $line;
            $ranOut = $ranOut || InstallMemory::ranOut($text);

            if ($message instanceof InstallStepMessage) {
                match ($message->type) {
                    InstallStepMessage::STEP => $reporter->step($text),
                    InstallStepMessage::REPORT => $reporter->report($text),
                    InstallStepMessage::ERROR => $reporter->error($text),
                    default => $outcome = $message,
                };
            } elseif (trim($line) !== '') {
                $tail = substr($tail . $line . "\n", -self::OUTPUT_TAIL_BYTES);
                $reporter->report($line);
            }
        };

        // The answers can hold a new administrator's password, so they go in through standard input:
        // a command line and the environment can be read by others on the machine.
        $process = $this->process($step, $inputData, json_encode(['input' => $inputData->toArray(), ...$request], JSON_THROW_ON_ERROR));
        $pending = [Process::OUT => '', Process::ERR => ''];
        try {
            $exitCode = $process->run(static function (string $type, string $buffer) use (&$pending, $receive): void {
                $lines = explode("\n", $pending[$type] . $buffer);
                $pending[$type] = array_pop($lines);
                foreach ($lines as $line) {
                    $receive($line);
                }
            });
        } catch (ProcessSignaledException $processSignaledException) {
            // The system stopped the process, as it does when the machine itself has no memory left.
            $exitCode = 128 + $processSignaledException->getSignal();
        }

        array_map($receive, $pending);

        if ($exitCode === 0 && $outcome instanceof InstallStepMessage && $outcome->type === InstallStepMessage::FINISHED) {
            return $outcome;
        }

        throw_if($ranOut, InstallOutOfMemoryException::atStep($label, InstallMemory::limit()));
        throw_if($outcome instanceof InstallStepMessage && $outcome->type === InstallStepMessage::FAILED, InstallStepFailedException::class, $outcome?->text() ?? '');

        throw new InstallStepCutOffException(trim(__('capell-core::install.step_stopped', ['step' => $label, 'code' => $exitCode]) . "\n" . trim($tail)));
    }

    /**
     * @param  array<int, array{key: string, label: string}>  $plan
     * @return array<int, array{key: string, label: string}>
     */
    private function accept(InstallStepMessage $outcome, InstallRunState $state, array $plan): array
    {
        $userId = $outcome->data['resolvedUserId'] ?? null;
        if (is_int($userId)) {
            $state->useResolvedUserId($userId);
        }

        foreach (is_array($outcome->data['doctorWarnings'] ?? null) ? $outcome->data['doctorWarnings'] : [] as $warning) {
            if (is_array($warning) && is_string($warning['message'] ?? null) && is_int($warning['count'] ?? null)) {
                $state->doctorWarnings[] = ['message' => $warning['message'], 'count' => $warning['count']];
            }
        }

        $refreshed = [];
        foreach (is_array($outcome->data['plan'] ?? null) ? $outcome->data['plan'] : [] as $step) {
            if (is_array($step) && is_string($step['key'] ?? null) && is_string($step['label'] ?? null)) {
                $refreshed[] = ['key' => $step['key'], 'label' => $step['label']];
            }
        }

        return $refreshed === [] ? $plan : $refreshed;
    }

    private function process(string $step, InstallInputData $inputData, string $payload): Process
    {
        $process = $this->processFactory->make(
            [...$this->binaryResolver->php(), ...PhpMemoryLimit::arguments(), 'artisan', self::COMMAND, $step, '--no-interaction'],
            base_path(),
            [
                ...ArtisanProcessEnvironment::prepare(ComposerProcessEnvironment::forInstall($_SERVER)),
                // This process read APP_URL before the installer wrote the address to .env.
                'APP_URL' => $inputData->siteUrl,
                // It also read the panel mode before `--panel` wrote it to .env, and a value from there comes first.
                'CAPELL_PANEL_MODE' => InstallMode::current()->value,
                // With --quiet the step would not say how it went either. The installer itself decides what to show.
                'SHELL_VERBOSITY' => (string) max(0, (int) getenv('SHELL_VERBOSITY')),
            ],
        );
        // Downloading packages and building assets take as long as they take; each has a limit of its own.
        $process->setTimeout(null);
        $process->setInput($payload);
        $process->disableOutput();

        return $process;
    }

    private function noteWhereItStopped(string $stepKey, InstallRunState $state): void
    {
        try {
            resolve(InstallStepExecutor::class)->recordInterruption($stepKey, $state);
        } catch (Throwable $throwable) {
            // The step's own failure is what the person needs to read.
            report($throwable);
        }
    }
}
