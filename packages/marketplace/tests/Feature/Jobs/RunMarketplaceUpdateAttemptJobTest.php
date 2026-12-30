<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Actions\Extensions\VerifyInstalledExtensionAction;
use Capell\Core\Actions\Upgrade\PublishPendingMigrationsAction;
use Capell\Core\Actions\Upgrade\RunDatabaseMigrationsAction;
use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Actions\Upgrade\RunSettingsMigrationsAction;
use Capell\Core\Data\Extensions\ExtensionVerificationIssueData;
use Capell\Core\Data\Extensions\ExtensionVerificationReportData;
use Capell\Core\Data\MigrationPublishResult;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Support\Composer\ComposerStateSnapshot;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Marketplace\Actions\RestoreComposerStateAction;
use Capell\Marketplace\Actions\ResumeMarketplaceAttemptsAwaitingDeploymentAction;
use Capell\Marketplace\Actions\RetryMarketplaceInstallAttemptAction;
use Capell\Marketplace\Actions\RunPostOperationHealthCheckAction;
use Capell\Marketplace\Contracts\MarketplaceComposerRunner;
use Capell\Marketplace\Contracts\MarketplaceInstalledPackageVersionResolver;
use Capell\Marketplace\Data\MarketplaceHealthCheckResultData;
use Capell\Marketplace\Enums\MarketplaceHealthProbeOutcome;
use Capell\Marketplace\Enums\MarketplaceInstallFailureStage;
use Capell\Marketplace\Enums\MarketplaceInstallFailureType;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceOperationType;
use Capell\Marketplace\Jobs\RunMarketplaceUpdateAttemptJob;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Tests\Support\FakeMarketplaceListings;
use Capell\Marketplace\Tests\Support\RecordingMarketplaceComposerRunner;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(CreatesAdminUser::class);

const UPDATE_PACKAGE_NAME = 'capell-app/marketplace-update-package';

beforeEach(function (): void {
    PutExtensionFilesInPlaceAction::shouldRun()->byDefault()->andReturn(true);
    // These tests exercise the later lifecycle with synthetic packages, rather
    // than a Composer-installed distribution on disk.
    VerifyInstalledExtensionAction::shouldRun()->byDefault()->andReturnUsing(
        fn (string $name, ?string $constraint = null, ?string $previous = null): ExtensionVerificationReportData => new ExtensionVerificationReportData(
            $name,
            '3.0.0',
            $constraint,
            $previous,
            true,
            [],
            [],
            CarbonImmutable::now(),
        ),
    );
    app()->instance(MarketplaceInstalledPackageVersionResolver::class, new class implements MarketplaceInstalledPackageVersionResolver
    {
        #[Override]
        public function prettyVersion(string $composerName): ?string
        {
            return in_array($composerName, [UPDATE_PACKAGE_NAME, 'capell-app/never-registered-update-package'], true) ? '2.1.0' : null;
        }
    });
});

it('rejects unsafe persisted updates and retries using the installed version under the operation lock', function (string $constraint, string $installed, bool $retry): void {
    Queue::fake();
    $packagePath = registerUpdatablePackage();
    CapellCore::forcePackageInstalled(UPDATE_PACKAGE_NAME);
    fakeMigrationPipeline();
    fakeComposerRestore();
    $composer = succeedingComposerRunner();
    $attempt = updateAttempt([
        'status' => $retry ? MarketplaceInstallIntentStatus::Failed : MarketplaceInstallIntentStatus::Queued,
        'version_constraint' => $constraint,
        'context' => ['update_from_version' => '2.1.0'],
    ]);

    app()->instance(MarketplaceInstalledPackageVersionResolver::class, new readonly class($installed) implements MarketplaceInstalledPackageVersionResolver
    {
        public function __construct(private string $version) {}

        #[Override]
        public function prettyVersion(string $composerName): string
        {
            $competingLock = Cache::lock('capell-marketplace:composer-install', 1);
            expect($competingLock->get())->toBeFalse();

            return $this->version;
        }
    });

    try {
        if ($retry) {
            // A retry no longer carries the stored constraint forward: it asks
            // the marketplace again. The marketplace's newest version is not
            // newer than what is installed, so there is nothing to retry and
            // Composer is never reached.
            FakeMarketplaceListings::free($installed);
            // The operation-lock assertion above belongs to the job; a retry
            // looks the version up before any lock exists.
            app()->instance(MarketplaceInstalledPackageVersionResolver::class, new readonly class($installed) implements MarketplaceInstalledPackageVersionResolver
            {
                public function __construct(private string $version) {}

                #[Override]
                public function prettyVersion(string $composerName): string
                {
                    return $this->version;
                }
            });
            $source = $attempt;
            $attempt = RetryMarketplaceInstallAttemptAction::run($source);

            expect($attempt->retry_of_id)->toBe($source->getKey())
                ->and($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
                ->and($attempt->failure_reason)->toContain((string) __('capell-marketplace::marketplace.updates.no_update_available', ['package' => UPDATE_PACKAGE_NAME]));
            Queue::assertNothingPushed();
            expect($composer->ran())->toBeFalse();

            return;
        }

        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle($composer);

        expect($composer->ran())->toBeFalse()
            ->and($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::Failed)
            ->and($attempt->failure_reason)->toBe(__('capell-marketplace::marketplace.errors.unsafe_update_constraint'));
    } finally {
        File::deleteDirectory($packagePath);
    }
})->with([
    'persisted downgrade' => ['1.9.0', '2.1.0', false],
    'retry downgrade' => ['1.9.0', '2.1.0', true],
    'installed version advanced since acquisition' => ['2.4.0', '2.5.0', false],
    'retry after installed version advanced' => ['2.4.0', '2.5.0', true],
]);

/**
 * Register a real-enough package on disk so the job's discovery assertion is
 * exercised rather than stubbed. The registry, not a double, is what decides
 * whether an update is considered applied.
 */
function registerUpdatablePackage(): string
{
    $packagePath = sys_get_temp_dir() . '/capell-marketplace-update-package-' . uniqid();

    File::ensureDirectoryExists($packagePath);
    File::put($packagePath . '/composer.json', json_encode([
        'name' => UPDATE_PACKAGE_NAME,
        'autoload' => ['psr-4' => []],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: UPDATE_PACKAGE_NAME,
        surfaces: ['shared'],
        overrides: [
            'kind' => 'plugin',
            'displayName' => 'Marketplace Update Package',
        ],
    ), $packagePath));

    return $packagePath;
}

function updateAttempt(array $overrides = []): MarketplaceInstallAttempt
{
    return MarketplaceInstallAttempt::query()->create([
        'composer_name' => UPDATE_PACKAGE_NAME,
        'extension_slug' => 'marketplace-update-package',
        'extension_name' => 'Marketplace Update Package',
        'kind' => 'plugin',
        'status' => MarketplaceInstallIntentStatus::Queued,
        'operation' => MarketplaceOperationType::Update,
        'composer_command' => 'composer require ' . UPDATE_PACKAGE_NAME . ':^3.0.0',
        'version_constraint' => '^3.0.0',
        'queued_at' => now(),
        ...$overrides,
    ]);
}

/** @param list<string> $migrationsApplied */
function fakeMigrationPipeline(
    array $migrationsApplied = [],
    int $databaseExitCode = 0,
    bool $publishSucceeded = true,
): void {
    PublishPendingMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationPublishResult($publishSucceeded, $publishSucceeded, ''));

    RunDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult(0, 'Core migrated'));

    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturnUsing(function () use ($migrationsApplied, $databaseExitCode): MigrationRunResult {
            foreach ($migrationsApplied as $migrationName) {
                DB::table('migrations')->insert([
                    'migration' => $migrationName,
                    'batch' => 99,
                ]);
            }

            return new MigrationRunResult($databaseExitCode, 'published migrations ran');
        });

    RunSettingsMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult(0, 'settings migrated'));
}

function succeedingComposerRunner(): RecordingMarketplaceComposerRunner
{
    $runner = new RecordingMarketplaceComposerRunner('updated');

    app()->instance(MarketplaceComposerRunner::class, $runner);

    return $runner;
}

function failHealthCheck(string $reason): void
{
    app()->instance(RunPostOperationHealthCheckAction::class, new readonly class($reason)
    {
        public function __construct(private string $reason) {}

        public function handle(int $budgetSeconds): MarketplaceHealthCheckResultData
        {
            return new MarketplaceHealthCheckResultData(
                bootProbe: MarketplaceHealthProbeOutcome::Failed,
                httpProbe: MarketplaceHealthProbeOutcome::Skipped,
                failureReason: $this->reason,
            );
        }
    });
}

/**
 * Keep the real recovery `composer install` out of the suite. Bound as an
 * instance rather than mocked because RestoreComposerStateAction is final.
 */
function fakeComposerRestore(): void
{
    app()->instance(RestoreComposerStateAction::class, new class
    {
        public function handle(ComposerStateSnapshot $snapshot, int $timeoutSeconds = 300): bool
        {
            return true;
        }
    });
}

it('passes the new version constraint to composer and finishes the update', function (): void {
    // Bug caught: an updated extension kept the scripts and styles of its previous version.
    PutExtensionFilesInPlaceAction::shouldRun()->atLeast()->once()->andReturn(true);
    Notification::fake();
    test()->createUserWithRole('super_admin');

    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(['2026_08_05_000900_update_package_change']);
    $composer = succeedingComposerRunner();
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($composer->calls)->toBe([['name' => UPDATE_PACKAGE_NAME, 'constraint' => '^3.0.0']])
        ->and($attempt->status)->toBe(MarketplaceInstallIntentStatus::Succeeded)
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_extension_files_placed'))->exists())->toBeTrue()
        ->and($attempt->operation)->toBe(MarketplaceOperationType::Update)
        ->and($attempt->failure_reason)->toBeNull()
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_migrations_completed'))->exists())->toBeTrue()
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_notification_sent'))->exists())->toBeTrue();
});

// Bug caught: a worker made the admin panels after Composer, from the new files on top of the old code it had loaded.
it('has the admin panels made before Composer changes the files', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline();
    $composer = succeedingComposerRunner();
    $attempt = updateAttempt();

    $panels = new class($composer) extends PanelRegistry
    {
        /** @var list<bool> Whether Composer had run, each time somebody asked for the panels. */
        public array $asked = [];

        public function __construct(private readonly RecordingMarketplaceComposerRunner $composer) {}

        #[Override]
        public function all(): array
        {
            $this->asked[] = $this->composer->ran();

            return parent::all();
        }
    };
    $panels->panels = resolve(PanelRegistry::class)->panels;

    app()->instance(PanelRegistry::class, $panels);

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle($composer);
    } finally {
        File::deleteDirectory($packagePath);
    }

    expect($composer->ran())->toBeTrue()
        ->and($panels->asked)->not->toBeEmpty()
        ->and($panels->asked[0])->toBeFalse();
});

it('never reuses an already downloaded package, because that is the version being replaced', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline();
    $composer = succeedingComposerRunner();
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    expect($composer->calls)->toHaveCount(1)
        ->and($attempt->refresh()->events()
            ->where('message', __('capell-marketplace::marketplace.operations.timeline_composer_skipped_downloaded'))
            ->exists())->toBeFalse();
});

it('restores the previous version when the health check fails and no migration ran', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline();
    fakeComposerRestore();
    succeedingComposerRunner();
    failHealthCheck('The site did not boot after the update.');
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::HealthCheck->value)
        ->and($attempt->failure_type)->toBe(MarketplaceInstallFailureType::HealthCheckFailed->value)
        // Nothing migrated, so the composer rollback really did put the site
        // back and the operator is told exactly that and nothing more.
        ->and($attempt->failure_reason)->toBe('The site did not boot after the update.')
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_rollback_completed'))->exists())->toBeTrue()
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_rollback_schema_retained'))->exists())->toBeFalse();
});

it('tells the operator the schema was not rolled back when the health check fails after migrating', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(['2026_08_05_000901_update_package_adds_a_column']);
    fakeComposerRestore();
    succeedingComposerRunner();
    failHealthCheck('The site did not boot after the update.');
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::HealthCheck->value)
        // The distinct type is the point: "health check failed" would send the
        // operator to look at the extension, when what actually needs attention
        // is a database the rollback could not touch.
        ->and($attempt->failure_type)->toBe(MarketplaceInstallFailureType::SchemaAheadOfCode->value)
        ->and($attempt->failure_reason)->toContain('were NOT undone')
        // The cause is never lost, it just stops being the headline.
        ->and($attempt->failure_reason)->toContain('The site did not boot after the update.')
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_rollback_schema_retained'))->exists())->toBeTrue();

    $schemaEvent = $attempt->events()
        ->where('message', __('capell-marketplace::marketplace.operations.timeline_rollback_schema_retained'))
        ->firstOrFail();

    expect($schemaEvent->context['schema_retained'] ?? null)->toBeTrue()
        ->and($schemaEvent->context['applied_migrations'] ?? [])
        ->toContain('2026_08_05_000901_update_package_adds_a_column');
});

it('fails on the migration stage when the migrations themselves fail', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(databaseExitCode: 1);
    fakeComposerRestore();
    succeedingComposerRunner();
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::Migration->value)
        ->and($attempt->failure_type)->toBe(MarketplaceInstallFailureType::MigrationFailed->value)
        ->and($attempt->failure_reason)->toContain('database migrations for this update exited 1');
});

it('fails on the migration stage when pending migrations cannot be published', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(publishSucceeded: false);
    fakeComposerRestore();
    succeedingComposerRunner();
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::Migration->value)
        ->and($attempt->failure_type)->toBe(MarketplaceInstallFailureType::MigrationFailed->value)
        ->and($attempt->failure_reason)->toContain('could not be published into the host application');
});

it('reports a partially applied migration batch as a schema that stayed ahead', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(['2026_08_05_000902_half_of_the_batch'], databaseExitCode: 1);
    fakeComposerRestore();
    succeedingComposerRunner();
    $attempt = updateAttempt();

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();

    expect($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::Migration->value)
        ->and($attempt->failure_type)->toBe(MarketplaceInstallFailureType::SchemaAheadOfCode->value)
        ->and($attempt->failure_reason)->toContain('were NOT undone');
});

it('fails an update whose package is no longer discoverable after composer ran', function (): void {
    Notification::fake();
    fakeMigrationPipeline();
    fakeComposerRestore();
    succeedingComposerRunner();

    $attempt = updateAttempt(['composer_name' => 'capell-app/never-registered-update-package']);

    new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle(resolve(MarketplaceComposerRunner::class));

    $attempt->refresh();

    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::PackageDiscovery->value)
        ->and($attempt->failure_reason)->toContain('was not discovered by Capell');
});

it('verifies an update against the version observed under the lock before running migrations', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    CapellCore::forcePackageInstalled(UPDATE_PACKAGE_NAME);
    fakeMigrationPipeline();
    fakeComposerRestore();
    $composer = succeedingComposerRunner();
    $checksum = str_repeat('b', 64);
    $attempt = updateAttempt(['context' => ['update_from_version' => '1.0.0', 'release_checksum' => $checksum]]);
    $issue = new ExtensionVerificationIssueData('checksum_mismatch', 'bad', 'retry');
    VerifyInstalledExtensionAction::shouldRun()->once()->with(UPDATE_PACKAGE_NAME, '^3.0.0', '2.1.0', 'marketplace-update-package', $checksum, '')
        ->andReturn(new ExtensionVerificationReportData(UPDATE_PACKAGE_NAME, '3.0.0', '^3.0.0', '2.1.0', false, [$issue], [], CarbonImmutable::now()));
    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle($composer);
        expect($composer->ran())->toBeTrue()
            ->and($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::Failed)
            ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::Verification->value)
            ->and($attempt->context['rollback']['rolled_back'] ?? null)->toBeTrue()
            ->and($attempt->context['verification_report']['passed'] ?? null)->toBeFalse()
            ->and($attempt->events()->where('stage', MarketplaceInstallFailureStage::Migration->value)->exists())->toBeFalse()
            ->and($attempt->events()->where('stage', MarketplaceInstallFailureStage::HealthCheck->value)->exists())->toBeFalse();
    } finally {
        File::deleteDirectory($packagePath);
    }
});

it('finishes an update the site deploy already delivered without running Composer on the site', function (): void {
    Queue::fake();
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    CapellCore::forcePackageInstalled(UPDATE_PACKAGE_NAME);
    fakeMigrationPipeline();
    fakeComposerRestore();
    $composer = succeedingComposerRunner();
    $installed = new class implements MarketplaceInstalledPackageVersionResolver
    {
        public string $version = '2.1.0';

        #[Override]
        public function prettyVersion(string $composerName): string
        {
            return $this->version;
        }
    };
    app()->instance(MarketplaceInstalledPackageVersionResolver::class, $installed);
    $attempt = updateAttempt([
        'status' => MarketplaceInstallIntentStatus::AwaitingDeployment,
        'context' => ['update_from_version' => '2.1.0'],
        'deployment' => ['status' => 'published', 'type' => 'pull_request', 'reference' => 'https://github.test/capell/pulls/7'],
    ]);
    VerifyInstalledExtensionAction::shouldRun()->once()->with(UPDATE_PACKAGE_NAME, '^3.0.0', '2.1.0', 'marketplace-update-package', null, null)
        ->andReturn(new ExtensionVerificationReportData(UPDATE_PACKAGE_NAME, '3.0.1', '^3.0.0', '2.1.0', true, [], [], CarbonImmutable::now()));

    try {
        // The pull request is not merged yet: this release still runs 2.1.0.
        ResumeMarketplaceAttemptsAwaitingDeploymentAction::run();
        expect($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::AwaitingDeployment);
        Queue::assertNothingPushed();

        // The deploy is live with 3.0.1.
        $installed->version = '3.0.1';
        ResumeMarketplaceAttemptsAwaitingDeploymentAction::run();
        expect($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::Queued);
        Queue::assertPushed(RunMarketplaceUpdateAttemptJob::class, fn (RunMarketplaceUpdateAttemptJob $job): bool => $job->uniqueId() === (string) $attempt->getKey());

        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle($composer);
    } finally {
        File::deleteDirectory($packagePath);
    }

    $attempt->refresh();
    expect($composer->ran())->toBeFalse()
        ->and($attempt->status)->toBe(MarketplaceInstallIntentStatus::Succeeded)
        ->and($attempt->failure_reason)->toBeNull()
        ->and($attempt->events()->where('message', __('capell-marketplace::marketplace.operations.timeline_migrations_completed'))->exists())->toBeTrue();

    // The upgrade log says what changed, as it does when everything is updated.
    $entry = UpgradeLogEntry::query()->versionSnapshots()->where('key', UPDATE_PACKAGE_NAME)->sole();
    expect($entry->metaGet('from_version'))->toBe('2.1.0')
        ->and($entry->metaGet('to_version'))->toBe('3.0.1');
});

it('writes nothing to the upgrade log when the update is taken back', function (): void {
    Notification::fake();
    $packagePath = registerUpdatablePackage();
    fakeMigrationPipeline(databaseExitCode: 1);
    fakeComposerRestore();
    $composer = succeedingComposerRunner();
    $attempt = updateAttempt(['context' => ['update_from_version' => '2.0.0']]);

    try {
        new RunMarketplaceUpdateAttemptJob((int) $attempt->getKey())->handle($composer);
    } finally {
        File::deleteDirectory($packagePath);
    }

    expect($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and(UpgradeLogEntry::query()->versionSnapshots()->exists())->toBeFalse();
});
