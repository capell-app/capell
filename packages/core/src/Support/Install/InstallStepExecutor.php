<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Actions\FirstRun\RecordInstallSuiteAction;
use Capell\Core\Actions\Install\BuildInstallFrontendAssetsAction;
use Capell\Core\Actions\Install\BuildInstallResumeCommandAction;
use Capell\Core\Actions\Install\CallArtisanCommandAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\CreateAdditionalInstallUsersAction;
use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Actions\Install\GenerateSitemapAction;
use Capell\Core\Actions\Install\GrantInstallUserAdminAccessAction;
use Capell\Core\Actions\Install\InstallDeveloperToolingAction;
use Capell\Core\Actions\Install\InstallFilamentPanelAction;
use Capell\Core\Actions\Install\InstallPackagesAction;
use Capell\Core\Actions\Install\PrepareEnvironmentAction;
use Capell\Core\Actions\Install\PrepareFreshInstallAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\PublishCapellMigrationsAction;
use Capell\Core\Actions\Install\PublishPackageMigrationsAction;
use Capell\Core\Actions\Install\PublishVendorMigrationsAction;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Actions\Install\RequireExtraPackagesAction;
use Capell\Core\Actions\Install\ResolveInstallUserAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Actions\Install\RunMigrationsAction;
use Capell\Core\Actions\RecordImportedPageVersionsAction;
use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Data\Install\InstallStoppedStepData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Events\CapellInstallationCompleted;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Site;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Filament\FilamentServiceProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class InstallStepExecutor
{
    private const string FILAMENT_SERVICE_PROVIDER = FilamentServiceProvider::class;

    private const string INSTALL_PERMISSIONS_DOC_URL = 'https://docs.capell.app/getting-started/install/#install-time-write-permissions';

    public function execute(string $stepKey, InstallRunState $state): InstallRunState
    {
        if ($stepKey !== InstallPlan::STEP_PREFLIGHT_CHECKS) {
            InstallRunState::rememberInitialInstallation($state->inputData->initialInstallation);
            resolve(ApplicationInstallation::class)->begin();
        }

        $follows = $state->inputData->initialInstallation && $stepKey !== InstallPlan::STEP_PREFLIGHT_CHECKS;
        if ($follows) {
            InstallRunState::followOwnWrites();
        }

        config(['app.url' => $state->inputData->siteUrl]);
        // A process of its own read bootstrap/providers.php when it started, and with it every panel there is.
        if (! $state->stepsHaveOwnProcess) {
            InstallFilamentPanelAction::registerPanelProviders();
        }

        CapellCore::clearExtensionCache();

        $stepFailed = false;

        try {
            $result = $this->executeStep($stepKey, $state);
            if ($state->inputData->initialInstallation && $stepKey !== InstallPlan::STEP_PREFLIGHT_CHECKS) {
                InstallRunState::checkpointInitialInstallation();
            }

            if ($stepKey === InstallPlan::STEP_MARK_CORE_INSTALLED) {
                // Only the install command says how to resume, and only it still builds assets and signs the person in.
                InstallRunState::completeInitialInstallation(closingWorkFollows: $state->resumeCommand !== null);
                InstallRunState::clearStoppedStep();
            }

            return $result;
        } catch (Throwable $throwable) {
            $stepFailed = true;
            try {
                if ($state->inputData->initialInstallation && $stepKey !== InstallPlan::STEP_PREFLIGHT_CHECKS) {
                    InstallRunState::checkpointInitialInstallation();
                }
            } catch (Throwable $checkpointFailure) {
                report($checkpointFailure);
            }

            $this->rememberStoppedStep($stepKey, $state);

            throw $throwable;
        } finally {
            if ($follows) {
                InstallRunState::stopFollowingOwnWrites();
            }

            try {
                CapellCore::clearExtensionCache();
            } catch (Throwable $cleanupFailure) {
                throw_unless($stepFailed, $cleanupFailure);

                try {
                    report($cleanupFailure);
                } catch (Throwable) {
                    // Reporting must not replace the primary install-step failure.
                }
            }
        }
    }

    /** A step was cut off with its process: note where, and what it left in the database, for the next run. */
    public function recordInterruption(string $stepKey, InstallRunState $state): void
    {
        // Only what the installer wrote is its own; somebody else may have changed the database meanwhile.
        if ($state->inputData->initialInstallation && $stepKey !== InstallPlan::STEP_PREFLIGHT_CHECKS && InstallRunState::hasPendingInitialInstallation()) {
            InstallRunState::checkpointInitialInstallation();
        }

        $this->rememberStoppedStep($stepKey, $state);
    }

    private function rememberStoppedStep(string $stepKey, InstallRunState $state): void
    {
        try {
            InstallRunState::recordStoppedStep(new InstallStoppedStepData(
                key: $stepKey,
                label: InstallPlan::labelForStep(InstallPlan::build($state->inputData), $stepKey),
                resumeCommand: $state->resumeCommand ?? BuildInstallResumeCommandAction::run($state->inputData),
                passwordOmitted: $state->passwordOmitted,
            ));
        } catch (Throwable $throwable) {
            // Recording is diagnostic only; it must not replace the step failure.
            report($throwable);
        }
    }

    private function runInitialMigrations(InstallRunState $state): void
    {
        $packages = array_values(array_unique([...$state->inputData->packages, ...$state->inputData->extraPackages]));
        $collisions = FindTableCollisionsAction::run($packages, $state->inputData->legacyTables);
        if ($collisions !== []) {
            $names = array_map(static fn ($collision): string => $collision->table, $collisions);
            throw new RuntimeException((string) __('capell-core::install.tables.choice_required', ['tables' => implode(', ', $names)]));
        }

        RunMigrationsAction::run($state->reporter, includeSettings: false);
    }

    private function executeStep(string $stepKey, InstallRunState $state): InstallRunState
    {
        if (InstallPlan::isPackageRequireStep($stepKey)) {
            $this->requireExtraPackage($state, InstallPlan::packageNameFromStep($stepKey));

            return $state;
        }

        if (InstallPlan::isPackageInstallStep($stepKey)) {
            $this->installPackage($state, InstallPlan::packageNameFromStep($stepKey));

            return $state;
        }

        if (InstallPlan::isPackageSetupStep($stepKey)) {
            $this->setupPackage($state, InstallPlan::packageNameFromStep($stepKey));

            return $state;
        }

        if (InstallPlan::isPackageDemoStep($stepKey)) {
            $this->demoPackage($state, InstallPlan::packageNameFromStep($stepKey));

            return $state;
        }

        if (InstallPlan::isPackageAfterInstallStep($stepKey)) {
            $this->afterInstallPackage($state, InstallPlan::packageNameFromStep($stepKey));

            return $state;
        }

        match ($stepKey) {
            InstallPlan::STEP_PREFLIGHT_CHECKS => RunInstallPreflightChecksAction::run($state->inputData, $state->reporter),
            InstallPlan::STEP_PREPARE_FRESH_INSTALL => PrepareFreshInstallAction::run($state->reporter),
            InstallPlan::STEP_PREPARE_ENVIRONMENT => $this->prepareEnvironment($state),
            InstallPlan::STEP_PUBLISH_VENDOR_MIGRATIONS, InstallPlan::STEP_PUBLISH_EXTRA_VENDOR_MIGRATIONS => PublishVendorMigrationsAction::run($state->reporter),
            InstallPlan::STEP_PUBLISH_CAPELL_MIGRATIONS => PublishCapellMigrationsAction::run($state->reporter, publishSettings: false),
            InstallPlan::STEP_PUBLISH_PACKAGE_MIGRATIONS => $this->publishPackageMigrations($state),
            InstallPlan::STEP_RUN_MIGRATIONS_PRE => $this->runInitialMigrations($state),
            InstallPlan::STEP_PUBLISH_CAPELL_SETTINGS_MIGRATIONS => $this->publishSettingsMigrations($state),
            InstallPlan::STEP_RUN_MIGRATIONS_MID => RunMigrationsAction::run($state->reporter),
            InstallPlan::STEP_RUN_MIGRATIONS_POST => $this->finalizeInstall($state),
            InstallPlan::STEP_RESOLVE_USER => $this->resolveInstallUser($state),
            InstallPlan::STEP_INSTALL_FILAMENT_PANEL => InstallFilamentPanelAction::run($state->reporter),
            InstallPlan::STEP_INSTALL_DEVELOPER_TOOLING => $this->installDeveloperTooling($state),
            InstallPlan::STEP_INTEGRATE_ADMIN_PANEL => $this->integrateAdminPanel($state),
            InstallPlan::STEP_CLEAR_CACHES => ClearCachesAction::run(
                $this->installCachesToClear($state->inputData->cachesToClear),
                $state->reporter,
            ),
            InstallPlan::STEP_SEED_DATABASE => $this->seedDatabase($state),
            InstallPlan::STEP_REBUILD_RESOURCES => $this->rebuildResources($state),
            InstallPlan::STEP_INSTALL_WELCOME_ROUTE => $this->installWelcomeRoute($state),
            InstallPlan::STEP_GENERATE_SITEMAP => GenerateSitemapAction::run($state->reporter),
            InstallPlan::STEP_RUN_DOCTOR_SUMMARY => $this->runDoctorSummary($state),
            InstallPlan::STEP_MARK_CORE_INSTALLED => $this->markCoreInstalled($state),
            default => throw new RuntimeException(sprintf('Unknown install step: %s', $stepKey)),
        };

        return $state;
    }

    /**
     * Package manifests must be rebuilt before the later install health check,
     * independently of the caller's optional cache selection.
     *
     * @param  array<string>  $cachesToClear
     * @return array<string>
     */
    private function installCachesToClear(array $cachesToClear): array
    {
        if (in_array('all', $cachesToClear, true)) {
            return $cachesToClear;
        }

        return array_values(array_unique([...$cachesToClear, 'packages']));
    }

    private function publishPackageMigrations(InstallRunState $state): void
    {
        PublishPackageMigrationsAction::run(
            packages: $this->packageMigrationTargets($state),
            reporter: $state->reporter,
            publishSettings: false,
        );
    }

    private function publishSettingsMigrations(InstallRunState $state): void
    {
        PublishCapellMigrationsAction::run($state->reporter, publishSchema: false);

        PublishPackageMigrationsAction::run(
            packages: $this->packageMigrationTargets($state),
            reporter: $state->reporter,
            publishSchema: false,
        );
    }

    private function requireExtraPackage(InstallRunState $state, string $packageName): void
    {
        if ($state->stepsHaveOwnProcess) {
            // What the package before this one needs in the application, now that it is loaded. The step
            // after the last download does the same for the last package.
            $this->prepareRequiredApplicationPatches($state);
            RequireExtraPackagesAction::run([$packageName], $state->reporter, loadHere: false);

            return;
        }

        RequireExtraPackagesAction::run([$packageName], $state->reporter);

        $this->registerComposerDiscoveredProviders();
        $this->refreshInstalledPackageMetadata();
        CapellCore::clearExtensionCache();
        $state->refreshSelectedPackages()->markPackageMetadataRefreshed();

        $this->prepareRequiredApplicationPatches($state);
    }

    private function prepareEnvironment(InstallRunState $state): void
    {
        // Preinstalled packages skip Composer but still need the application bootstrap patches.
        $this->prepareRequiredApplicationPatches($state);
        PrepareEnvironmentAction::run($state->reporter);
    }

    private function prepareRequiredApplicationPatches(InstallRunState $state): void
    {
        PrepareInstallApplicationAction::run(
            inputData: $state->inputData,
            hasFilamentAdminPanelProvider: false,
            interactive: false,
            useFreshDemoDefaults: false,
            reporter: $state->reporter,
            confirmPatch: static fn (InstallPatchConfirmation $confirmation): bool => false,
            recordManualInstallChange: fn (string $message) => $state->reporter->error($message),
            requiredPatchesOnly: true,
        );
    }

    private function installDeveloperTooling(InstallRunState $state): void
    {
        InstallDeveloperToolingAction::run(
            $state->reporter,
            $state->inputData->configureBoostDeveloperTooling,
            $state->inputData->developerToolingPackage,
        );

        $this->registerComposerDiscoveredProviders();
        $this->refreshInstalledPackageMetadata();
        CapellCore::clearExtensionCache();
        $state->refreshSelectedPackages();
    }

    private function refreshInstalledPackageMetadata(): void
    {
        $packageRegistry = resolve(CapellPackageRegistry::class);

        foreach (resolve(InstalledPackageManifestDiscovery::class)->discover() as $manifest) {
            $packageRegistry->refreshInstalledManifestPackage(
                $manifest,
                CapellCore::getInstalledPrettyVersion($manifest->name),
            );
        }
    }

    /**
     * Composer's package discovery runs in the Composer child process. Register
     * newly discovered providers here so this installer process can continue.
     */
    private function registerComposerDiscoveredProviders(): void
    {
        $manifestPath = base_path('bootstrap/cache/packages.php');
        if (! is_file($manifestPath)) {
            return;
        }

        // Composer has just written the file, and OPcache keeps what a running command read before.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($manifestPath, true);
        }

        $manifest = require $manifestPath;
        if (! is_array($manifest)) {
            return;
        }

        // Registering a provider after `booted` runs its booted callbacks
        // immediately, which is how an installed package contributes its
        // boot-only surfaces mid-install. Open the frozen registries for it.
        resolve(PackageSurfaceRegistrar::class)->duringPackageInstallation(function () use ($manifest): void {
            collect($manifest)
                ->flatMap(fn (mixed $package): array => is_array($package) && is_array($package['providers'] ?? null)
                    ? $package['providers']
                    : [])
                ->filter(fn (mixed $providerClass): bool => is_string($providerClass) && class_exists($providerClass))
                ->unique()
                ->sortBy(fn (string $providerClass): int => $this->composerProviderPriority($providerClass))
                ->each(function (string $providerClass): void {
                    RegisterProviderCommandsInCurrentProcessAction::run(
                        static fn () => app()->register($providerClass),
                    );
                });
        });
    }

    private function composerProviderPriority(string $providerClass): int
    {
        if ($providerClass === self::FILAMENT_SERVICE_PROVIDER) {
            return 0;
        }

        if (str_starts_with($providerClass, 'Filament\\')) {
            return 10;
        }

        if (str_starts_with($providerClass, 'Capell\\')) {
            return 30;
        }

        return 20;
    }

    /**
     * @return Collection<string, PackageData>
     */
    private function packageMigrationTargets(InstallRunState $state): Collection
    {
        $packages = CapellCore::getPackages(withoutCore: false)
            ->filter(fn (PackageData $package): bool => $package->isCore()
                && ! in_array($package->name, ['capell-app/capell', 'capell-app/core'], true))
            ->merge($state->selectedPackages())
            ->reject(fn (PackageData $package): bool => in_array($package->name, ['capell-app/capell', 'capell-app/core'], true))
            ->reject(fn (PackageData $package): bool => $package->getInstallCommand() !== null && $package->getInstallCommand() !== '')
            ->unique(fn (PackageData $package): string => $package->name)
            ->keyBy(fn (PackageData $package): string => $package->name);

        return resolve(PackageWorkflowPlanner::class)->order($packages);
    }

    private function resolveInstallUser(InstallRunState $state): void
    {
        $user = ResolveInstallUserAction::run(
            userId: $state->inputData->userId,
            newUser: $state->inputData->newUser,
            reporter: $state->reporter,
        );

        GrantInstallUserAdminAccessAction::run($user, $state->reporter);
        $state->setResolvedUser($user);
    }

    private function finalizeInstall(InstallRunState $state): void
    {
        RunMigrationsAction::run($state->reporter);

        if ($state->inputData->additionalUsers === []) {
            return;
        }

        CreateAdditionalInstallUsersAction::run(
            users: $state->inputData->additionalUsers,
            reporter: $state->reporter,
            site: $this->resolveDefaultSite(),
        );
    }

    private function resolveDefaultSite(): ?Site
    {
        if (! Schema::hasTable((new Site)->getTable())) {
            return null;
        }

        return Site::query()->where('default', true)->first() ?? Site::query()->first();
    }

    private function installPackage(InstallRunState $state, string $packageName): void
    {
        $this->refreshPackageMetadata($state);

        resolve(InstallPackagesAction::class)->installPackage(
            $state->inputData,
            $state->resolvedUser(),
            $packageName,
            $state->reporter,
        );
    }

    private function refreshPackageMetadata(InstallRunState $state): void
    {
        if ($state->packageMetadataIsRefreshed()) {
            return;
        }

        $this->refreshInstalledPackageMetadata();
        CapellCore::clearExtensionCache();
        $state->refreshSelectedPackages()->markPackageMetadataRefreshed();
    }

    private function setupPackage(InstallRunState $state, string $packageName): void
    {
        resolve(InstallPackagesAction::class)->setupPackage(
            $state->inputData,
            $state->resolvedUser(),
            $packageName,
            $state->reporter,
        );
    }

    private function afterInstallPackage(InstallRunState $state, string $packageName): void
    {
        resolve(InstallPackagesAction::class)->afterInstallPackage(
            $state->inputData,
            $state->resolvedUser(),
            $packageName,
            $state->reporter,
        );
    }

    private function demoPackage(InstallRunState $state, string $packageName): void
    {
        resolve(InstallPackagesAction::class)->demoPackage(
            $state->inputData,
            $state->resolvedUser(),
            $packageName,
            $state->reporter,
        );
    }

    private function integrateAdminPanel(InstallRunState $state): void
    {
        if (! $this->shouldRunAdminPanelIntegration($state)) {
            return;
        }

        $state->reporter->step('Integrating Capell Admin with Filament panel…');

        $result = CallArtisanCommandAction::run('capell:admin-setup', [
            '--integration-only' => true,
            '--panel' => $state->inputData->adminPanel,
            '--configurators' => $state->inputData->adminDiscoverSchemas === []
                ? 'auto'
                : $this->formatAdminDiscoverConfigurators($state->inputData->adminDiscoverSchemas),
            '--no-colors' => ! $state->inputData->adminAddColors,
            '--no-widgets' => ! $state->inputData->adminAddWidgets,
            '--no-navigation' => ! $state->inputData->adminAddNavigation,
            '--force' => true,
        ]);

        $output = $result->combinedOutput();
        if ($output !== '') {
            $state->reporter->report($output);
        }

        if ($result->exitCode !== 0) {
            throw new RuntimeException(sprintf("Command 'capell:admin-setup' failed with exit code %d.", $result->exitCode));
        }
    }

    private function seedDatabase(InstallRunState $state): void
    {
        $state->reporter->step('Seeding database…');

        $exitCode = Artisan::call('db:seed', [
            '--force' => true,
        ]);

        $output = trim(Artisan::output());
        if ($output !== '') {
            $state->reporter->report($output);
        }

        if ($exitCode !== 0) {
            throw new RuntimeException(sprintf("Command 'db:seed' failed with exit code %d.", $exitCode));
        }

        $state->reporter->report('✓ Database seeded');
    }

    private function rebuildResources(InstallRunState $state): void
    {
        $state->reporter->step('Rebuilding frontend resources…');

        try {
            BuildInstallFrontendAssetsAction::run($state->reporter);
            $state->reporter->report('✓ Frontend resources rebuilt');
        } catch (RuntimeException $runtimeException) {
            $state->reporter->error('⚠ Frontend resources were not rebuilt.');
            $state->reporter->error(__('capell-core::install.recovery.build_failed'));
            $state->reporter->error($runtimeException->getMessage());

            throw $runtimeException;
        }
    }

    private function installWelcomeRoute(InstallRunState $state): void
    {
        $state->reporter->step('Removing existing home route…');

        try {
            $installed = resolve(WelcomeRouteInstaller::class)->install();
        } catch (Throwable $throwable) {
            $state->reporter->error('⚠ Existing home route was not removed automatically.');
            $state->reporter->error('Manual changes are required for .env or routes/web.php after install.');
            $state->reporter->error($throwable->getMessage());
            $state->reporter->error('Review the install-time write permissions and manual patch list: ' . self::INSTALL_PERMISSIONS_DOC_URL);

            return;
        }

        $state->reporter->report($installed
            ? '✓ Existing home route removed'
            : '✓ No removable home route found; skipped');
    }

    private function runDoctorSummary(InstallRunState $state): void
    {
        $this->syncAdminPermissions($state);

        if (! PutExtensionFilesInPlaceAction::run($state->reporter->report(...))) {
            $state->reporter->error((string) __('capell-core::extensions.files.failed', ['command' => PutExtensionFilesInPlaceAction::COMMAND]));
        }

        $state->reporter->step('Running Capell health summary…');

        $exitCode = $this->runDoctorSummaryCommand($state);

        if ($exitCode !== 0) {
            $state->reporter->error('⚠ Capell health summary found issues.');
            $state->reporter->error('Installation stopped because the required health checks did not pass.');

            throw new RuntimeException('Capell health summary failed.');
        }
    }

    private function runDoctorSummaryCommand(InstallRunState $state): int
    {
        return $this->runDoctorSummaryInFreshProcess($state);
    }

    private function runDoctorSummaryInFreshProcess(InstallRunState $state): int
    {
        $reportPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'capell-doctor-' . bin2hex(random_bytes(16));
        $reportFile = fopen($reportPath, 'x+b');
        throw_unless(is_resource($reportFile), RuntimeException::class, 'Unable to create a temporary health report.');

        try {
            throw_unless(chmod($reportPath, 0600), RuntimeException::class, 'Unable to secure the temporary health report.');
            fclose($reportFile);
            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                [
                    'capell:doctor',
                    '--install-summary',
                    '--skip-package-doctors',
                    '--no-interaction',
                    '--report-json=' . $reportPath,
                ],
                function (string $line) use ($state): void {
                    $state->reporter->report($line);
                },
            );
            $report = json_decode((string) file_get_contents($reportPath), true);
            if ($exitCode === 0 && (! is_array($report) || ! is_array($report['checks'] ?? null))) {
                $state->doctorWarnings[] = ['message' => 'The health report could not be read; run php artisan capell:doctor.', 'count' => 1];
            } elseif (is_array($report) && is_array($report['checks'] ?? null)) {
                foreach ($report['checks'] as $check) {
                    if (! is_array($check)) {
                        continue;
                    }

                    $count = $check['evidence']['warning_count'] ?? 0;
                    if (is_int($count) && $count > 0 && is_string($check['message'] ?? null)) {
                        $state->doctorWarnings[] = ['message' => $check['message'], 'count' => $count];
                    } elseif (($check['outcome'] ?? null) === 'warning' && is_string($check['message'] ?? null)) {
                        $state->doctorWarnings[] = ['message' => $check['message'], 'count' => 1];
                    }
                }
            }

            return $exitCode;
        } finally {
            if (is_resource($reportFile)) {
                fclose($reportFile);
            }

            unlink($reportPath);
        }
    }

    private function syncAdminPermissions(InstallRunState $state): void
    {
        if (! $this->shouldSyncAdminPermissions($state)) {
            return;
        }

        $state->reporter->step('Syncing admin permissions…');

        // On a fresh install the Filament AdminPanelProvider is created and
        // integrated on disk during this same process (filament:install +
        // capell:admin-setup), so it was never booted here and Filament has no
        // default panel. Permission sync reads Filament::getResources(), which
        // throws NoDefaultPanelSetException in that state. Run it in a fresh
        // process so it boots the freshly integrated provider and sees the
        // default panel and all registered Capell resources. When a default
        // panel is already booted (e.g. re-running on an installed app), sync
        // in-process to avoid spawning a subprocess.
        $synchronizer = app()->bound(AdminPermissionSynchronizer::class)
            ? resolve(AdminPermissionSynchronizer::class)
            : null;

        if (($synchronizer === null || ! $synchronizer->hasBootedPanel()) && $this->runAdminPermissionSyncInFreshProcess($state)) {
            $state->reporter->report('✓ Admin permissions synced');

            return;
        }

        if ($synchronizer === null) {
            return;
        }

        $synchronizer->syncForInstall();
        $state->reporter->report('✓ Admin permissions synced');
    }

    private function runAdminPermissionSyncInFreshProcess(InstallRunState $state): bool
    {
        $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
            [
                'capell:admin-sync-permissions',
                '--mode=install',
                '--no-interaction',
            ],
            function (string $line) use ($state): void {
                $state->reporter->report($line);
            },
            timeout: null,
        );

        throw_if($exitCode !== 0, RuntimeException::class, 'Capell admin permission sync failed in a fresh process during install.');

        return true;
    }

    private function markCoreInstalled(InstallRunState $state): void
    {
        CapellExtension::query()->updateOrCreate(
            ['composer_name' => 'capell-app/core'],
            [
                'name' => 'Capell Core',
                'status' => ExtensionStatusEnum::Enabled,
                'installed_at' => now(),
                'is_paid_marketplace_extension' => false,
            ],
        );

        RecordInstallSuiteAction::run($state->inputData->suiteKey);

        // Pages seeded during install are written before their translations, so no save recorded a version. Give each
        // one its first version, so Version history is not empty for a page the dashboard lists as changed.
        Site::query()->each(static function (Site $site): void {
            RecordImportedPageVersionsAction::run($site);
        });

        Event::dispatch(new CapellInstallationCompleted);

        // Last, after every package has seeded its pages: only a site a first install made is offered guided setup.
        // A demo install is built content, not a blank site, so it is never offered setup.
        if ($state->inputData->initialInstallation && ! $state->inputData->demoContent) {
            MarkFreshInstallSitesAction::run();
        }

        $state->reporter->report('✓ Installation complete!');
    }

    /**
     * @param  array<int, array{in: string, for: string}>  $configurators
     */
    private function formatAdminDiscoverConfigurators(array $configurators): string
    {
        return collect($configurators)
            ->map(fn (array $configurator): string => $configurator['in'] . '=' . $configurator['for'])
            ->implode(',');
    }

    /**
     * @param  Collection<string, PackageData>|null  $selectedPackages
     */
    private function shouldRunAdminPanelIntegration(InstallRunState $state, ?Collection $selectedPackages = null): bool
    {
        if (! $state->inputData->integrateAdminPanel || $state->inputData->seedDefaultData) {
            return false;
        }

        if (in_array('capell-app/admin', $state->inputData->packages, true)) {
            return true;
        }

        return ($selectedPackages ?? $state->selectedPackages())->contains(
            fn (PackageData $package): bool => $package->name === 'capell-app/admin',
        );
    }

    private function shouldSyncAdminPermissions(InstallRunState $state): bool
    {
        // Embedded roles live in Capell's own table; the sync would write the host's permission tables.
        if (InstallMode::isEmbedded()) {
            return false;
        }

        if (in_array('capell-app/admin', $state->inputData->packages, true)) {
            return true;
        }

        return $state->selectedPackages()->contains(
            fn (PackageData $package): bool => $package->name === 'capell-app/admin',
        );
    }
}
