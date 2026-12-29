<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\OrchestrateInstallAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Contracts\InstallOrchestrationHost;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\InstallOrchestrationData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\InstallClosingWork;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Patching\Patch;
use Capell\Core\Support\Patching\PatchStatus;

it('coordinates the complete console install sequence through a presentation host', function (): void {
    $inputData = new InstallInputData(
        siteUrl: 'https://example.test',
        packages: ['capell-app/core'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        extraPackages: [],
    );
    $reporter = new NullProgressReporter;
    $calls = [];
    $host = new class($calls) implements InstallOrchestrationHost
    {
        /** @param array<int, string> $calls */
        public function __construct(private array &$calls) {}

        #[Override]
        public function prepareApplication(InstallInputData $inputData, ProgressReporter $reporter): void
        {
            $this->calls[] = 'prepare';
        }

        #[Override]
        public function outputPlan(InstallInputData $inputData): void
        {
            $this->calls[] = 'plan';
        }

        #[Override]
        public function upgradeFilament(): void
        {
            $this->calls[] = 'filament';
        }

        #[Override]
        public function buildFrontendAssets(): void
        {
            $this->calls[] = 'npm';
        }

        #[Override]
        public function reportManualChanges(): void
        {
            $this->calls[] = 'manual';
        }

        #[Override]
        public function finalizeInstall(InstallInputData $inputData, InstallRunResultData $result): void
        {
            expect($result->doctorStatus)->toBe('passed')->and($result->completedSteps)->toBe(['install-package:vendor/dependency', InstallPlan::STEP_REBUILD_RESOURCES]);
            $this->calls[] = 'finalize';
        }
    };

    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->once()->with($inputData, $reporter)->andReturnUsing(function () use (&$calls): InstallRunResultData {
        $calls[] = 'install';

        return new InstallRunResultData(selectedPackages: [], completedSteps: ['install-package:vendor/dependency'], doctorStatus: 'passed');
    });
    $clearCaches = Mockery::mock(ClearCachesAction::class);
    $clearCaches->shouldReceive('handle')->with(['all'], $reporter)->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'caches';
    });
    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, $clearCaches),
        $inputData,
        new InstallOrchestrationData(
            outputPlan: true,
            runNpmBuild: true,
            cachesToClear: ['all'],
        ),
        $reporter,
        $host,
    );

    expect($calls)->toContain('install', 'npm');

    $install = (int) array_search('install', $calls, true);
    $build = (int) array_search('npm', $calls, true);

    // Preparing again after the install covers what the install itself added, in time for the build.
    expect(array_slice($calls, 0, $install))->toContain('plan', 'prepare')
        ->and(array_slice($calls, $install, $build - $install))->toContain('prepare', 'filament')
        ->and(array_slice($calls, $build))->toContain('caches', 'manual')
        ->and(end($calls))->toBe('finalize');
});

it('skips optional console operations when they were not requested', function (): void {
    $inputData = new InstallInputData(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
    $reporter = new NullProgressReporter;
    $host = Mockery::mock(InstallOrchestrationHost::class);
    $host->shouldReceive('prepareApplication')->with($inputData, $reporter);
    $host->shouldNotReceive('outputPlan', 'buildFrontendAssets');
    $host->shouldReceive('upgradeFilament', 'reportManualChanges')->atLeast()->once();
    $host->shouldReceive('finalizeInstall')
        ->once()
        ->with(
            $inputData,
            Mockery::on(fn (InstallRunResultData $result): bool => $result->doctorStatus === 'passed' && $result->completedSteps === ['install-package:vendor/dependency']),
        );

    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->once()->with($inputData, $reporter)->andReturn(new InstallRunResultData(selectedPackages: [], completedSteps: ['install-package:vendor/dependency'], doctorStatus: 'passed'));
    $clearCaches = Mockery::mock(ClearCachesAction::class);
    $clearCaches->shouldReceive('handle')->atLeast()->once()->with(['packages'], $reporter);
    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, $clearCaches),
        $inputData,
        new InstallOrchestrationData(
            outputPlan: false,
            runNpmBuild: false,
            cachesToClear: [],
        ),
        $reporter,
        $host,
    );
});

it('withholds finalisation when an explicitly requested frontend build fails', function (): void {
    $input = new InstallInputData(siteUrl: 'https://example.test', packages: ['capell-app/frontend'], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false);
    $reporter = new NullProgressReporter;
    $host = Mockery::mock(InstallOrchestrationHost::class);
    $host->shouldReceive('prepareApplication')->with($input, $reporter);
    $host->shouldReceive('upgradeFilament');
    $host->shouldReceive('buildFrontendAssets')->once()->andThrow(new RuntimeException('Frontend build failed'));
    $host->shouldNotReceive('finalizeInstall');
    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->once()->with($input, $reporter)->andReturn(new InstallRunResultData(['capell-app/frontend'], [], 'passed'));
    $clearCaches = Mockery::mock(ClearCachesAction::class);
    $clearCaches->shouldNotReceive('handle');

    expect(function () use ($runInstall, $clearCaches, $input, $reporter, $host): void {
        runBoundAction(
            OrchestrateInstallAction::class,
            new OrchestrateInstallAction($runInstall, $clearCaches),
            $input,
            new InstallOrchestrationData(outputPlan: false, runNpmBuild: true, cachesToClear: []),
            $reporter,
            $host,
        );
    })->toThrow(RuntimeException::class, 'Frontend build failed');
});

it('prepares newly registered panel patches before the final frontend build', function (bool $interactive, bool $accepted): void {
    $input = new InstallInputData(siteUrl: 'https://example.test', packages: [], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false);
    $reporter = new NullProgressReporter;
    // Own the registry for this install-order fixture; application providers
    // may contribute unrelated patches for their separate Testbench files.
    app()->instance(InstallPatchRegistry::class, new InstallPatchRegistry);
    $providerInstalled = false;
    $themeApplied = false;
    $confirmation = new InstallPatchConfirmation(label: 'Apply panel theme');
    $patch = Mockery::mock(Patch::class);
    $patch->shouldReceive('probe')->andReturnUsing(function () use (&$themeApplied): PatchStatus {
        /** @var bool $themeApplied */
        return $themeApplied ? PatchStatus::AlreadyApplied : PatchStatus::Applicable;
    });
    $patch->shouldReceive('label')->andReturn('Panel theme');
    if (! $interactive || $accepted) {
        $patch->shouldReceive('apply')->once()->andReturnUsing(function () use (&$themeApplied): void {
            $themeApplied = true;
        });
    } else {
        $patch->shouldNotReceive('apply');
    }

    $host = Mockery::mock(InstallOrchestrationHost::class);
    $host->shouldReceive('prepareApplication')->with($input, $reporter)
        ->andReturnUsing(function () use ($input, $reporter, &$providerInstalled, $interactive, $accepted): void {
            PrepareInstallApplicationAction::run(
                inputData: $input,
                hasFilamentAdminPanelProvider: $providerInstalled,
                interactive: $interactive,
                useFreshDemoDefaults: false,
                reporter: $reporter,
                confirmPatch: static fn (InstallPatchConfirmation $choice): bool => $accepted,
                recordManualInstallChange: static function (string $message): void {
                    throw new RuntimeException($message);
                },
            );
        });
    $host->shouldReceive('upgradeFilament');
    $host->shouldReceive('buildFrontendAssets')->once()->andReturnUsing(function () use (&$themeApplied, $interactive, $accepted): void {
        expect($themeApplied)->toBe(! $interactive || $accepted);
    });
    $host->shouldReceive('reportManualChanges', 'finalizeInstall')->atLeast()->once();
    $host->shouldNotReceive('outputPlan');
    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->once()->with($input, $reporter)
        ->andReturnUsing(function () use (&$providerInstalled, $patch, $confirmation): InstallRunResultData {
            $providerInstalled = true;
            resolve(InstallPatchRegistry::class)->register(
                static fn (InstallPatchContext $context): ?Patch => $context->hasFilamentAdminPanelProvider ? $patch : null,
                confirmation: $confirmation,
                key: 'test.late-panel-theme',
            );

            return new InstallRunResultData([], [], 'passed');
        });
    $clearCaches = Mockery::mock(ClearCachesAction::class);
    $clearCaches->shouldReceive('handle')->atLeast()->once()->with(['packages'], $reporter);

    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, $clearCaches),
        $input,
        new InstallOrchestrationData(outputPlan: false, runNpmBuild: true, cachesToClear: []),
        $reporter,
        $host,
    );
})->with([
    'unattended install' => [false, false],
    'accepted interactive patch' => [true, true],
    'declined interactive patch' => [true, false],
]);

it('has the package list made last, after the caches, when each piece of work has its own process', function (array $caches): void {
    $input = new InstallInputData(siteUrl: 'https://example.test', packages: [], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false);
    $runner = new class implements InstallStepRunner
    {
        /** @var list<string> */
        public array $works = [];

        #[Override]
        public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array
        {
            return $plan;
        }

        #[Override]
        public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): array
        {
            $this->works[] = $work;

            return [];
        }
    };
    $host = Mockery::mock(InstallOrchestrationHost::class)->shouldIgnoreMissing();
    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->andReturn(new InstallRunResultData(selectedPackages: [], completedSteps: ['install-package:vendor/dependency'], doctorStatus: 'passed'));
    $clearCaches = Mockery::mock(ClearCachesAction::class);
    $clearCaches->shouldNotReceive('handle');

    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, $clearCaches, $runner),
        $input,
        new InstallOrchestrationData(outputPlan: false, runNpmBuild: false, cachesToClear: $caches),
        new NullProgressReporter,
        $host,
    );

    expect($runner->works)->toContain(InstallClosingWork::CACHES)
        ->and(end($runner->works))->toBe(InstallClosingWork::PACKAGE_LIST);
})->with(['all caches' => [['all']], 'none, but with new packages' => [[]]]);
