<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\OrchestrateInstallAction;
use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Contracts\InstallOrchestrationHost;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\InstallOrchestrationData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Tests\Support\OrdinaryRuntimeChildFixture;
use Capell\Core\Tests\Support\RuntimeLifecycleFixture;

/**
 * Installs the fixture package as capell:install does: in processes of their own, of which this one sees only what
 * they left in the database. Composer offers Laravel the main provider alone, as for Blog and Email Studio.
 */
function installFixturePackageElsewhere(): RuntimeLifecycleFixture
{
    $name = RuntimeLifecycleFixture::$packageName;
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: $name,
        providers: ['runtime' => [RuntimeLifecycleFixture::class], 'admin' => [OrdinaryRuntimeChildFixture::class]],
    )), '1.0.0');
    CapellCore::getPackage($name)->serviceProviderClass = RuntimeLifecycleFixture::class;
    CapellCore::forcePackageInstalled($name, false);
    $provider = new RuntimeLifecycleFixture(app());
    app()->register($provider);

    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->andReturnUsing(static function () use ($name): InstallRunResultData {
        CapellCore::markPackageInstalled($name);

        return new InstallRunResultData(selectedPackages: [$name], completedSteps: [], doctorStatus: 'passed');
    });

    runInstallationInOtherProcesses($runInstall);

    return $provider;
}

function runInstallationInOtherProcesses(RunInstallAction $runInstall): void
{
    $otherProcesses = new class implements InstallStepRunner
    {
        #[Override]
        public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array
        {
            return $plan;
        }

        #[Override]
        public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): array
        {
            return [];
        }
    };

    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, Mockery::mock(ClearCachesAction::class), $otherProcesses),
        new InstallInputData(siteUrl: 'https://example.test', packages: [RuntimeLifecycleFixture::$packageName], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false),
        new InstallOrchestrationData(outputPlan: false, runNpmBuild: false, cachesToClear: []),
        new NullProgressReporter,
        Mockery::mock(InstallOrchestrationHost::class)->shouldIgnoreMissing(),
    );
}

it('knows the new packages in a command that goes on after the installation', function (): void {
    $provider = installFixturePackageElsewhere();

    expect($provider->registrations)->toBe(['runtime'])
        ->and(app()->getProvider(OrdinaryRuntimeChildFixture::class)?->calls)->toBe(1);

    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe(['runtime']);
});

it('leaves the new packages out of the installer itself, which ends there and has little memory', function (): void {
    $previous = request()->server('argv');
    request()->server->set('argv', ['artisan', 'capell:install']);

    try {
        $provider = installFixturePackageElsewhere();

        expect($provider->registrations)->toBe([])
            ->and(app()->providerIsLoaded(OrdinaryRuntimeChildFixture::class))->toBeFalse();
    } finally {
        request()->server->set('argv', $previous);
    }
});

it('does not start a package again that was there before the installation', function (): void {
    $provider = installFixturePackageElsewhere();
    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->andReturn(new InstallRunResultData(selectedPackages: [], completedSteps: [], doctorStatus: 'passed'));

    runInstallationInOtherProcesses($runInstall);

    expect($provider->registrations)->toBe(['runtime']);
});
