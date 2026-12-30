<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\PackageWorkflowPlanner;
use Capell\Core\Support\Install\Patches\EmbeddedPanelPluginPatch;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Core\Support\Install\RegisteredInstallPatch;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Patching\PatchStatus;
use Closure;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class PrepareInstallApplicationAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Closure(InstallPatchConfirmation): ?bool  $confirmPatch  The user's answer, or null when they were not asked.
     * @param  Closure(string): void  $recordManualInstallChange
     */
    public function handle(
        InstallInputData $inputData,
        bool $hasFilamentAdminPanelProvider,
        bool $interactive,
        bool $useFreshDemoDefaults,
        ProgressReporter $reporter,
        Closure $confirmPatch,
        Closure $recordManualInstallChange,
        bool $requiredPatchesOnly = false,
    ): void {
        $selectedPackageNames = array_values(array_unique([
            ...$inputData->packages,
            ...$inputData->extraPackages,
        ]));

        $selectedPackageNames = array_values(array_unique([
            ...$selectedPackageNames,
            ...resolve(PackageWorkflowPlanner::class)->expandAndOrder(
                CapellCore::getPackages(),
                $selectedPackageNames,
                $inputData->freshInstall,
            )->keys()->all(),
        ]));

        $patchContext = new InstallPatchContext(
            packageNames: $selectedPackageNames,
            hasFilamentAdminPanelProvider: $hasFilamentAdminPanelProvider,
            adminPanel: $inputData->adminPanel,
        );

        foreach ($this->patches($inputData, $patchContext) as $registeredPatch) {
            if ($requiredPatchesOnly && $registeredPatch->confirmation instanceof InstallPatchConfirmation) {
                continue;
            }

            $patch = $registeredPatch->patch;
            // The lines name classes of the admin package. Written before its download, they stop the application, and
            // with it every step of the installation. The step after the download adds them.
            if ($patch instanceof UserModelPatch && ! $patch->canLoadWhatItAdds()) {
                continue;
            }

            $status = $patch->probe();

            if ($status === PatchStatus::AlreadyApplied) {
                continue;
            }

            if ($status !== PatchStatus::Applicable) {
                $recordManualInstallChange(sprintf(
                    '%s: patch status is "%s".',
                    $patch->label(),
                    $status->value,
                ));

                $reporter->error(sprintf(
                    '⚠ %s was not applied automatically. Manual changes may be required.',
                    $patch->label(),
                ));

                continue;
            }

            $confirmation = $registeredPatch->confirmation;
            $asks = $confirmation instanceof InstallPatchConfirmation && $interactive && ! $useFreshDemoDefaults;
            $answer = $asks ? $confirmPatch($confirmation) : null;
            // An unanswered prompt skips the patch for this run without becoming a remembered decline.
            $accepted = ! $asks || $answer === true;

            if ($answer !== null && $patch instanceof RemembersInstallPatchDecision) {
                $patch->rememberDecision($answer);
            }

            // Without a fresh answer, an earlier decline stands until the user opts in again.
            if (! $asks && $confirmation instanceof InstallPatchConfirmation && $patch instanceof RemembersInstallPatchDecision && $patch->declined()) {
                $accepted = false;
            }

            if ($confirmation instanceof InstallPatchConfirmation && ! $accepted) {
                if ($confirmation->skippedMessage !== null) {
                    $reporter->report($confirmation->skippedMessage);
                }

                continue;
            }

            $reporter->step('Applying install guide patch: ' . $patch->label());

            try {
                $patch->apply();
            } catch (Throwable $throwable) {
                $recordManualInstallChange(sprintf(
                    '%s: %s',
                    $patch->label(),
                    $throwable->getMessage(),
                ));

                $reporter->error(sprintf(
                    '⚠ %s was not applied automatically. Manual changes may be required.',
                    $patch->label(),
                ));
                $reporter->error($throwable->getMessage());
            }
        }
    }

    /**
     * An embedded install changes one file of the host's: the panel provider it names, which gets the
     * embedded plugin line. The User model, panel theme, Vite input and bootstrap patches are never offered.
     *
     * @return list<RegisteredInstallPatch>
     */
    private function patches(InstallInputData $inputData, InstallPatchContext $patchContext): array
    {
        if (! InstallMode::isEmbedded()) {
            return resolve(InstallPatchRegistry::class)->patchesFor($patchContext);
        }

        return $inputData->adminPanel === null ? [] : [new RegisteredInstallPatch(new EmbeddedPanelPluginPatch($inputData->adminPanel))];
    }
}
