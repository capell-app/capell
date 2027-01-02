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
use Capell\Core\Tests\Support\LegacyEnableRuntimeFixture;
use Capell\Core\Tests\Support\LoaderDependencyRuntimeFixture;
use Capell\Core\Tests\Support\LoaderDependentRuntimeFixture;
use Capell\Core\Tests\Support\OrdinaryRuntimeChildFixture;
use Capell\Core\Tests\Support\RuntimeLifecycleFixture;

/**
 * Installs the fixture package as capell:install does: in processes of their own, of which this one sees only what
 * they left in the database. Composer offers Laravel the main provider alone, as for Blog and Email Studio.
 */
function installFixturePackageElsewhere(bool $fail = false, ?string $requirement = null, ProgressReporter $reporter = new NullProgressReporter): RuntimeLifecycleFixture
{
    $name = RuntimeLifecycleFixture::$packageName;
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: $name,
        providers: ['runtime' => [RuntimeLifecycleFixture::class], 'admin' => [OrdinaryRuntimeChildFixture::class]],
    )), '1.0.0');
    CapellCore::getPackage($name)->serviceProviderClass = RuntimeLifecycleFixture::class;
    CapellCore::getPackage($name)->requirements = $requirement === null ? [] : [$requirement];
    CapellCore::forcePackageInstalled($name, false);
    $provider = new RuntimeLifecycleFixture(app());
    $provider->fail = $fail;

    app()->register($provider);

    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->andReturnUsing(static function () use ($name, $requirement): InstallRunResultData {
        if ($requirement !== null) {
            CapellCore::markPackageInstalled($requirement);
        }

        CapellCore::markPackageInstalled($name);

        return new InstallRunResultData(selectedPackages: [$name], completedSteps: [], doctorStatus: 'passed');
    });

    runInstallationInOtherProcesses($runInstall, $reporter);

    return $provider;
}

function runInstallationInOtherProcesses(RunInstallAction $runInstall, ProgressReporter $reporter = new NullProgressReporter): void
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

    // Whatever happens to a package here, the installation is brought to its end.
    $host = Mockery::mock(InstallOrchestrationHost::class);
    $host->shouldIgnoreMissing();
    $host->shouldReceive('finalizeInstall')->once();

    runBoundAction(
        OrchestrateInstallAction::class,
        new OrchestrateInstallAction($runInstall, Mockery::mock(ClearCachesAction::class), $otherProcesses),
        new InstallInputData(siteUrl: 'https://example.test', packages: [RuntimeLifecycleFixture::$packageName], languages: ['en'], demoContent: false, cachesToClear: [], generateSitemap: false, generateStaticSite: false),
        new InstallOrchestrationData(outputPlan: false, runNpmBuild: false, cachesToClear: []),
        $reporter,
        $host,
    );
}

it('knows the new packages in a command that goes on after the installation', function (): void {
    $provider = installFixturePackageElsewhere();

    expect($provider->registrations)->toBe(['runtime'])
        ->and(app()->getProvider(OrdinaryRuntimeChildFixture::class)?->calls)->toBe(1);

    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe(['runtime']);
});

it('starts several new packages that are each only partly loaded so far', function (): void {
    LoaderDependentRuntimeFixture::$order = [];
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: 'test/loader-dependency',
        providers: ['runtime' => [LoaderDependencyRuntimeFixture::class]],
    )), '1.0.0');

    $provider = installFixturePackageElsewhere(requirement: 'test/loader-dependency');

    expect(LoaderDependentRuntimeFixture::$order)->toBe(['dependency'])
        ->and($provider->registrations)->toBe(['runtime']);
});

it('finishes the installation when a new package cannot start here, and names it', function (): void {
    $reporter = Mockery::mock(ProgressReporter::class);
    $reporter->shouldIgnoreMissing();
    $reporter->shouldReceive('error')->once()->with(Mockery::on(static fn (string $line): bool => str_contains($line, RuntimeLifecycleFixture::$packageName)));

    $provider = installFixturePackageElsewhere(fail: true, reporter: $reporter);

    expect($provider->registrations)->toBe([])
        ->and(CapellCore::isPackageEnabled(RuntimeLifecycleFixture::$packageName))->toBeFalse();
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
    CapellCore::registerPackage(LegacyEnableRuntimeFixture::$packageName, serviceProviderClass: LegacyEnableRuntimeFixture::class);
    CapellCore::markPackageInstalled(LegacyEnableRuntimeFixture::$packageName);
    $old = app()->register(LegacyEnableRuntimeFixture::class);
    $provider = installFixturePackageElsewhere();
    $runInstall = Mockery::mock(RunInstallAction::class);
    $runInstall->shouldReceive('runWithResult')->andReturn(new InstallRunResultData(selectedPackages: [], completedSteps: [], doctorStatus: 'passed'));

    runInstallationInOtherProcesses($runInstall);

    expect($provider->registrations)->toBe(['runtime'])
        ->and($old->calls)->toBe(1);
});
