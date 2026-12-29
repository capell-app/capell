<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\Assets\PlaceFinishedStylesAction;
use Capell\Core\Actions\RuntimeRefresh\RestartQueueWorkersAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Models\Site;
use Capell\Core\Support\Process\ProcessExecutionSupport;
use Capell\Frontend\Data\Assets\FrontendDependencyPlanData;
use Capell\Frontend\Enums\FrontendPackageManager;
use Capell\Frontend\Exceptions\FrontendResourcePlanException;
use Capell\Frontend\Support\Assets\FrontendViteInputRegistry;
use Capell\Frontend\Support\Assets\PreviousViteBuild;
use Capell\Frontend\Support\Assets\ViteManifestReader;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class ApplyFrontendInstallationAction
{
    use AsFake;
    use AsObject;

    private const int PROCESS_TIMEOUT_SECONDS = 900;

    public function __construct(
        private readonly Filesystem $files,
        private readonly FrontendViteInputRegistry $viteInputs,
    ) {}

    public function handle(FrontendDependencyPlanData $plan, bool $development = false, ?ProgressReporter $reporter = null, bool $errorPages = true): void
    {
        $canBuild = $development || ProcessExecutionSupport::hasExecutable($plan->manager->value);
        // Its closing line asks for an npm build, which a machine without npm cannot run.
        PrepareFrontendInstallationAction::run($plan, $canBuild ? $reporter : null);

        if (! $canBuild && $this->useFinishedStyles($plan->manager, $reporter, $errorPages)) {
            return;
        }

        $installCommands = $plan->installCommands();
        foreach ($installCommands as $command) {
            $this->runCommand($command, $reporter, 'Capell remediation: resolve the dependency constraints reported above, then re-run the exact command from the plan.');
        }

        // Every dependency can already be declared in package.json, which leaves
        // the plan with nothing to install. The build still needs node_modules.
        if ($installCommands === [] && ! is_dir(base_path('node_modules'))) {
            $this->runCommand([$plan->manager->value, 'install'], $reporter, 'Capell remediation: run the package manager install in the application root, then re-run the displayed build command.');
        }

        $remediation = 'Capell remediation: install the planned dependencies, verify the generated input manifest, and re-run the displayed build command.';

        if ($development) {
            $this->runCommand([$plan->manager->value, 'run', 'dev'], $reporter, $remediation);

            return;
        }

        $previousBuild = PreviousViteBuild::keep($this->files);

        try {
            $this->runCommand([$plan->manager->value, 'run', 'build'], $reporter, $remediation);
        } finally {
            $previousBuild->restoreMissing();
        }

        $this->refreshStoredPages($reporter, $errorPages);
    }

    /** False when the packages bring no finished styles or need a build, or when the site builds its own styles. */
    private function useFinishedStyles(FrontendPackageManager $manager, ?ProgressReporter $reporter, bool $errorPages): bool
    {
        $needBuild = $this->viteInputs->all();

        // A page that links one of these loses every stylesheet while the manifest lacks it.
        if ($needBuild !== []) {
            $reporter?->report((string) __('capell-core::install.finished_styles.needs_build', [
                'manager' => $manager->value,
                'files' => implode(', ', $needBuild),
            ]));

            return false;
        }

        if (! PlaceFinishedStylesAction::run()) {
            $reporter?->report((string) __('capell-core::install.finished_styles.not_used', ['manager' => $manager->value]));

            return false;
        }

        $reporter?->report((string) __('capell-core::install.finished_styles.used', ['manager' => $manager->value]));
        $this->refreshStoredPages($reporter, $errorPages);

        return true;
    }

    /**
     * Stored pages name the previous build's files, so they are rendered again with the new ones. Error pages are
     * files that no visit renders again, and a new site has none until its first build, so they are made here.
     */
    private function refreshStoredPages(?ProgressReporter $reporter, bool $errorPages): void
    {
        try {
            // A running worker remembers the old manifest and would store the old file names again.
            RestartQueueWorkersAction::run();
            RefreshStoredPublicPagesAction::run();

            // This process may have read the manifest of the build before.
            app()->forgetInstance(ViteManifestReader::class);

            foreach ($errorPages ? Site::query()->toBase()->pluck('id') : [] as $siteId) {
                RegenerateSiteErrorPagesAction::run((int) $siteId);
            }
        } catch (Throwable $throwable) {
            // Assets can be built where there is no database, for example in a build pipeline.
            $reporter?->report('The assets are built, but stored pages could not be refreshed: ' . $throwable->getMessage());
        }
    }

    /** @param list<string> $command */
    private function runCommand(array $command, ?ProgressReporter $reporter, string $remediation): void
    {
        $result = Process::path(base_path())->timeout(self::PROCESS_TIMEOUT_SECONDS)->run($command);
        foreach ([$result->output(), $result->errorOutput()] as $output) {
            if ($output !== '') {
                $reporter?->report($output);
            }
        }

        throw_unless($result->successful(), FrontendResourcePlanException::class, $remediation);
    }
}
