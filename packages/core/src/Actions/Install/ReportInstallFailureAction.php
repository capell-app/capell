<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Contracts\StepProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallSiteUrl;
use Capell\Core\Support\Process\KnownArtisanCommands;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ReportInstallFailureAction
{
    use AsFake;
    use AsObject;

    /** @param list<string> $completedSteps */
    public function handle(InstallInputData $input, array $completedSteps, string $failedStep, ProgressReporter $reporter, bool $frontendExpected = false): void
    {
        if ($reporter instanceof StepProgressReporter) {
            $reporter->abandon();
        }

        $reporter->error(__('capell-core::install.recovery.failed', ['step' => $failedStep]));
        $reporter->report(__('capell-core::install.recovery.completed', ['count' => count($completedSteps), 'steps' => implode(', ', $completedSteps)]));
        if ($failedStep === InstallPlan::STEP_REBUILD_RESOURCES) {
            $command = $frontendExpected || KnownArtisanCommands::has('capell:frontend-after-install')
                ? 'php artisan capell:frontend-after-install --apply --no-interaction'
                : 'npm install && npm run build';
            $reporter->report(__('capell-core::install.recovery.assets', ['command' => $command]));

            return;
        }

        $urlOption = InstallSiteUrl::validationError($input->siteUrl) === null
            ? ' --url=' . escapeshellarg(InstallSiteUrl::publicUrl($input->siteUrl))
            : '';
        // An embedded install is reviewed against its panel: a --packages plan would describe a standalone install.
        $command = 'php artisan capell:install --plan --no-interaction' . $urlOption
            . (InstallMode::isEmbedded() && $input->adminPanel !== null
                ? ' --panel=' . escapeshellarg(Str::after($input->adminPanel, base_path() . DIRECTORY_SEPARATOR))
                : ' --packages=' . escapeshellarg(implode(',', array_unique([...$input->packages, ...$input->extraPackages]))));
        $reporter->report(__('capell-core::install.recovery.inspect', ['command' => $command]));
    }
}
