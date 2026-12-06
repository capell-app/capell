<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\BuildExtensionDependencyGraphAction;
use Capell\Admin\Actions\Extensions\BuildExtensionDiagnosticsAction;
use Capell\Admin\Actions\Extensions\BuildExtensionOperationsSummaryAction;
use Capell\Admin\Actions\Extensions\BuildExtensionRuntimeCompatibilityAction;
use Capell\Admin\Actions\Extensions\BuildExtensionUpdateReadinessAction;
use Capell\Admin\Actions\Extensions\ListExtensionAuditEventsAction;
use Capell\Admin\Actions\Extensions\RepairComposerDriftAction;
use Capell\Admin\Contracts\Extensions\ExtensionDependencyProvider;
use Capell\Admin\Contracts\Extensions\ExtensionHealthProvider;
use Capell\Admin\Contracts\Extensions\ExtensionRuntimeCheckProvider;
use Capell\Admin\Contracts\Extensions\ExtensionUpdateMetadataProvider;
use Capell\Admin\Data\Extensions\ExtensionDependencyBlockData;
use Capell\Admin\Data\Extensions\ExtensionHealthAlertData;
use Capell\Admin\Data\Extensions\ExtensionOperationPackageData;
use Capell\Admin\Data\Extensions\ExtensionRuntimeCompatibilityData;
use Capell\Admin\Data\Extensions\ExtensionUpdateReadinessData;
use Capell\Admin\Enums\Extensions\ExtensionAttentionReason;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthFilamentWidget;
use Capell\Admin\Support\Extensions\ComposerDriftMetadata;
use Capell\Admin\Support\Extensions\ExtensionNavigationBadgeCounts;
use Capell\Admin\Tests\Feature\Extensions\Fixtures\ExtensionOperationsSummaryAccessiblePage;
use Capell\Admin\Tests\Feature\Extensions\Fixtures\ExtensionOperationsSummaryInaccessiblePage;
use Capell\Core\Actions\RequirePackageAction;
use Capell\Core\Enums\ExtensionHealthAlertCategory;
use Capell\Core\Enums\ExtensionHealthAlertSeverity;
use Capell\Core\Enums\ExtensionProviderRecoveryStateEnum;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\ExtensionHealthAlert;
use Capell\Core\Models\Site;
use Capell\Core\Support\Extensions\InstalledExtensionRepository;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class)->group('extension');

afterEach(function (): void {
    RequirePackageAction::resetProcessFactory();
});

beforeEach(function (): void {
    CapellCore::clearPackages();
    CapellCore::clearExtensionCache();
    BuildExtensionOperationsSummaryAction::forgetRequestCache();
    resolve(CapellPackageRegistry::class)->fill([]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return true;
        }

        public function has(string $composerName): bool
        {
            return false;
        }

        public function version(string $composerName): string
        {
            return '1.0.0';
        }
    });
});

it('keeps foreign site health alerts out of the operations summary', function (bool $cachedRequest): void {
    $packageName = 'vendor/site-health';
    registerOperationsSummaryManifest($packageName, ['displayName' => 'Site Health', 'version' => '1.0.0']);
    CapellExtension::query()->create([
        'composer_name' => $packageName, 'name' => 'Site Health', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now(),
    ]);
    $alpha = Site::factory()->create();
    $beta = Site::factory()->create();
    foreach ([null, $alpha->id, $beta->id] as $index => $siteId) {
        ExtensionHealthAlert::query()->create([
            'alert_id' => 'site-health-' . $index, 'source' => 'test', 'composer_name' => $packageName,
            'affected_site_id' => $siteId, 'severity' => ExtensionHealthAlertSeverity::Critical,
            'category' => ExtensionHealthAlertCategory::Security, 'title' => 'Site health alert',
            'message' => 'Private site diagnostic', 'signature' => 'test', 'issued_at' => now(),
        ]);
    }

    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $previousConsole = $console->getValue(app());
    $console->setValue(app(), ! $cachedRequest);
    try {
        foreach ([[$alpha->id], [$beta->id], []] as $index => $siteIds) {
            $actor = User::factory()->create();
            $actor->assignedSiteIds = collect($siteIds);
            test()->actingAs($actor);
            $summary = BuildExtensionOperationsSummaryAction::run();
            $expected = $index < 2 ? ['site-health-0', 'site-health-' . ($index + 1)] : ['site-health-0'];
            expect(collect($summary->package($packageName)?->healthAlerts)->pluck('id')->all())->toEqualCanonicalizing($expected)
                ->and(collect($summary->alerts)->pluck('id')->all())->toEqualCanonicalizing($expected);
        }

        test()->actingAsAdmin();
        expect(BuildExtensionOperationsSummaryAction::run()->package($packageName)?->healthAlerts)->toHaveCount(3);
    } finally {
        $console->setValue(app(), $previousConsole);
    }
})->with(['console' => false, 'cached HTTP request' => true]);

it('scopes cached navigation counts to site access', function (): void {
    $packageName = 'vendor/badge-site-scope';
    registerOperationsSummaryManifest($packageName, ['displayName' => 'Badge site scope', 'version' => '1.0.0']);
    CapellExtension::query()->create([
        'composer_name' => $packageName, 'name' => 'Badge site scope', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now(),
    ]);
    $site = Site::factory()->create();
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'badge-site-scope', 'source' => 'test', 'composer_name' => $packageName,
        'affected_site_id' => $site->id, 'severity' => ExtensionHealthAlertSeverity::Critical,
        'category' => ExtensionHealthAlertCategory::Security, 'title' => 'Private alert',
        'message' => 'Private diagnostic', 'required_action' => 'upgrade', 'signature' => 'test', 'issued_at' => now(),
    ]);
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $site->id]);

    test()->actingAs($actor);
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $previous = $console->getValue(app());
    $console->setValue(app(), false);

    try {
        expect(resolve(ExtensionNavigationBadgeCounts::class)->unhealthy())->toBe(1);
        $actor->assignedSiteIds = collect();
        expect(resolve(ExtensionNavigationBadgeCounts::class)->unhealthy())->toBe(0);
    } finally {
        $console->setValue(app(), $previous);
    }
});

it('refreshes cached health alerts when the same actor loses site access', function (): void {
    $packageName = 'vendor/revoked-site-health';
    registerOperationsSummaryManifest($packageName, ['displayName' => 'Site Health', 'version' => '1.0.0']);
    $site = Site::factory()->create();
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'revoked-health', 'source' => 'test', 'composer_name' => $packageName,
        'affected_site_id' => $site->id, 'severity' => ExtensionHealthAlertSeverity::Critical,
        'category' => ExtensionHealthAlertCategory::Security, 'title' => 'Private health alert',
        'message' => 'Private diagnostic', 'signature' => 'test', 'issued_at' => now(),
    ]);
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $site->id]);

    test()->actingAs($actor);
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $previous = $console->getValue(app());
    $console->setValue(app(), false);
    try {
        $first = BuildExtensionOperationsSummaryAction::run();
        expect(collect($first->alerts)->pluck('id')->all())->toBe(['revoked-health'])
            ->and(BuildExtensionOperationsSummaryAction::run())->toBe($first);
        $actor->assignedSiteIds = collect();
        expect(BuildExtensionOperationsSummaryAction::run()->alerts)->toBe([]);
    } finally {
        $console->setValue(app(), $previous);
    }
});

it('builds downstream extension update, dependency, runtime, and audit surfaces from the operations summary', function (): void {
    app()->instance('testing.update-readiness-provider', new class implements ExtensionUpdateMetadataProvider
    {
        public function updateReadiness(ExtensionOperationPackageData $package): ?ExtensionUpdateReadinessData
        {
            if ($package->packageName !== 'vendor/provider-override') {
                return null;
            }

            return new ExtensionUpdateReadinessData(
                packageName: $package->packageName,
                state: 'provider_review',
                currentVersion: $package->version,
                latestVersion: $package->latestVersion,
                blocker: 'provider policy requires manual review',
            );
        }
    });
    app()->tag(['testing.update-readiness-provider'], ExtensionUpdateMetadataProvider::TAG);

    app()->instance('testing.extension-dependency-provider', new class implements ExtensionDependencyProvider
    {
        public function blockers(ExtensionOperationPackageData $package): array
        {
            if ($package->packageName !== 'vendor/runtime-blocked') {
                return [];
            }

            return [
                new ExtensionDependencyBlockData(
                    packageName: 'vendor/runtime-blocked',
                    blockedPackageName: 'vendor/editorial-suite',
                    operation: 'update',
                    reason: 'requires_reviewed_license',
                ),
            ];
        }
    });
    app()->tag(['testing.extension-dependency-provider'], ExtensionDependencyProvider::TAG);

    app()->instance('testing.extension-runtime-provider', new class implements ExtensionRuntimeCheckProvider
    {
        public function checks(ExtensionOperationPackageData $package): array
        {
            if ($package->packageName !== 'vendor/major-jump') {
                return [];
            }

            return [
                new ExtensionRuntimeCompatibilityData(
                    packageName: $package->packageName,
                    state: 'warning',
                    requirements: ['php >= 8.4'],
                    message: 'Provider detected a runtime advisory.',
                ),
            ];
        }
    });
    app()->tag(['testing.extension-runtime-provider'], ExtensionRuntimeCheckProvider::TAG);

    registerOperationsSummaryManifest('capell-app/core', [
        'displayName' => 'Capell Core',
        'version' => '4.0.0',
    ]);
    CapellCore::forcePackageInstalled('capell-app/core');
    registerOperationsSummaryManifest('vendor/core-dependent', [
        'displayName' => 'Core Dependent',
        'version' => '1.0.0',
        'dependencies' => [
            'requires' => ['capell-app/core'],
        ],
    ]);
    CapellCore::forcePackageInstalled('vendor/core-dependent');

    foreach ([
        'vendor/major-jump' => ['version' => '1.2.3', 'latest_version' => '2.0.0'],
        'vendor/minor-jump' => ['version' => '1.2.3', 'latest_version' => '1.3.0'],
        'vendor/patch-jump' => ['version' => '1.2.3', 'latest_version' => '1.2.4'],
        'vendor/current' => ['version' => '1.2.3', 'latest_version' => '1.2.3'],
        'vendor/unknown' => ['version' => '1.2.3', 'latest_version' => null],
        'vendor/provider-override' => ['version' => '1.2.3', 'latest_version' => '1.4.0'],
        'vendor/runtime-blocked' => ['version' => '1.0.0', 'latest_version' => null],
        'vendor/uninstalled' => ['version' => '1.0.0', 'latest_version' => null],
    ] as $packageName => $metadata) {
        registerOperationsSummaryManifest($packageName, [
            'displayName' => str($packageName)->after('/')->headline()->toString(),
            'version' => $metadata['version'],
        ]);

        if ($packageName === 'vendor/uninstalled') {
            continue;
        }

        CapellExtension::query()->create([
            'composer_name' => $packageName,
            'name' => str($packageName)->after('/')->headline()->toString(),
            'version' => $metadata['version'],
            'status' => ExtensionStatusEnum::Enabled,
            'installed_at' => now(),
            'metadata' => array_filter([
                'latest_version' => $metadata['latest_version'],
            ], static fn (?string $value): bool => $value !== null),
            'is_paid_marketplace_extension' => $packageName === 'vendor/runtime-blocked',
            'marketplace_runtime_status' => $packageName === 'vendor/runtime-blocked' ? 'revoked' : null,
            'marketplace_runtime_allowed' => $packageName !== 'vendor/runtime-blocked',
        ]);
    }

    BuildExtensionOperationsSummaryAction::forgetRequestCache();

    $readiness = collect(BuildExtensionUpdateReadinessAction::run())->keyBy('packageName');
    $dependencyBlocks = collect(BuildExtensionDependencyGraphAction::run());
    $runtimeChecks = collect(BuildExtensionRuntimeCompatibilityAction::run())->groupBy('packageName');
    $auditEvents = collect(ListExtensionAuditEventsAction::run(limit: 3));

    expect($readiness->get('vendor/major-jump')?->state)->toBe('major_review')
        ->and($readiness->get('vendor/minor-jump')?->state)->toBe('minor_ready')
        ->and($readiness->get('vendor/patch-jump')?->state)->toBe('patch_ready')
        ->and($readiness->get('vendor/current')?->state)->toBe('none')
        ->and($readiness->get('vendor/unknown')?->state)->toBe('unknown')
        ->and($readiness->get('vendor/runtime-blocked')?->state)->toBe('blocked')
        ->and($readiness->get('vendor/provider-override')?->state)->toBe('provider_review')
        ->and($readiness->get('vendor/provider-override')?->blocker)->toBe('provider policy requires manual review')
        ->and($dependencyBlocks->firstWhere('packageName', 'capell-app/core')?->reason)->toBe('protected_core_package')
        ->and($dependencyBlocks->firstWhere('packageName', 'vendor/runtime-blocked')?->reason)->toBe('requires_reviewed_license')
        ->and($runtimeChecks->get('vendor/current')?->first()?->state)->toBe('pass')
        ->and($runtimeChecks->get('vendor/runtime-blocked')?->first())->toMatchObject(['state' => 'blocked', 'message' => 'revoked'])
        ->and($runtimeChecks->get('vendor/major-jump')?->last()?->message)->toBe('Provider detected a runtime advisory.')
        ->and($auditEvents)->toHaveCount(3)
        ->and($auditEvents->pluck('packageName')->all())->not->toContain('vendor/uninstalled');
});

it('alerts when an installed extension record no longer has a composer package manifest', function (): void {
    CapellExtension::query()->create([
        'composer_name' => 'vendor/missing-composer-entry',
        'name' => 'Missing Composer Entry',
        'description' => 'Previously installed extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => [
            'product_group' => 'Publishing',
            'tier' => 'premium',
        ],
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/missing-composer-entry');
    $alert = $package?->healthAlerts[0] ?? null;

    expect($package)->not->toBeNull()
        ->and($package->installed)->toBeTrue()
        ->and($package->available)->toBeFalse()
        ->and($package->blocked)->toBeTrue()
        ->and($package->needsAttention)->toBeTrue()
        ->and($package->healthState)->toBe('warning')
        ->and($alert)->not->toBeNull()
        ->and($alert->id)->toBe('composer_drift_' . hash('sha256', 'vendor/missing-composer-entry'))
        ->and($alert->severity)->toBe(ExtensionHealthAlertSeverity::Warning->value)
        ->and($alert->category)->toBe(ExtensionHealthAlertCategory::Package->value)
        ->and($summary->needsAttentionCount)->toBe(1)
        ->and($summary->blockedCount)->toBe(1)
        ->and($summary->installedCount)->toBe(1)
        ->and($summary->availableCount)->toBe(0)
        ->and($alert?->message)->toContain('no longer includes it')
        ->not->toContain('manifest')->not->toContain('Composer drift');

    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain('Check the Composer installation')->not->toContain('Check its licence and activation in Marketplace');
});

it('reports quarantined provider recovery state as a critical diagnostic', function (): void {
    $packageName = 'vendor/quarantined-provider';

    registerOperationsSummaryManifest($packageName, [
        'displayName' => 'Quarantined Provider',
        'version' => '1.0.0',
    ]);

    CapellExtension::query()->create([
        'composer_name' => $packageName,
        'name' => 'Quarantined Provider',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Failed,
        'provider_recovery_state' => ExtensionProviderRecoveryStateEnum::Quarantined,
        'provider_recovery_provider' => 'Vendor\\Quarantined\\ServiceProvider',
        'provider_recovery_reason' => 'Provider registration failed.',
        'provider_recovery_at' => now(),
        'provider_recovery_events' => [[
            'event' => 'quarantined',
            'actor' => 'system',
            'provider' => 'Vendor\\Quarantined\\ServiceProvider',
            'reason' => 'Provider registration failed.',
            'occurred_at' => now()->toIso8601String(),
        ]],
    ]);

    $package = BuildExtensionOperationsSummaryAction::run()->package($packageName);
    $alert = collect($package?->healthAlerts)->firstWhere('category', 'provider');
    $diagnostics = BuildExtensionDiagnosticsAction::run();
    $auditEvents = ListExtensionAuditEventsAction::run(limit: 10);

    expect($package?->runtimeAllowed)->toBeFalse()
        ->and($package?->runtimeStatus)->toBe('provider_quarantined')
        ->and($package?->healthState)->toBe('critical')
        ->and($alert?->severity)->toBe(ExtensionHealthAlertSeverity::Critical->value)
        ->and($alert?->protectedActionsBlocked)->toBeTrue()
        ->and(collect($diagnostics)->pluck('id'))->toContain($alert?->id)
        ->and(collect($auditEvents)->pluck('event'))->toContain('provider_quarantined');
});

it('alerts when a registered installed extension is missing from composer availability', function (): void {
    registerOperationsSummaryManifest('vendor/registered-but-missing', [
        'displayName' => 'Registered But Missing',
        'version' => '1.0.0',
    ]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return false;
        }
    });

    CapellExtension::query()->create([
        'composer_name' => 'vendor/registered-but-missing',
        'name' => 'Registered But Missing',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/registered-but-missing');
    $alert = $package?->healthAlerts[0] ?? null;

    expect($package)->not->toBeNull()
        ->and($package->installed)->toBeTrue()
        ->and($package->available)->toBeFalse()
        ->and($package->needsAttention)->toBeTrue()
        ->and($package->healthState)->toBe('warning')
        ->and($alert?->category)->toBe(ExtensionHealthAlertCategory::Package->value)
        ->and($summary->needsAttentionCount)->toBe(1)
        ->and($summary->availableCount)->toBe(0)
        ->and($alert?->message)->toContain('its code is missing from this site');
});

it('does not attempt to restore composer drift while building dashboard summaries', function (): void {
    config()->set('capell-admin.extensions.composer_drift.auto_fix', true);

    CapellExtension::query()->create([
        'composer_name' => 'vendor/auto-fixed-extension',
        'name' => 'Auto Fixed Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $requiredPackages = [];

    RequirePackageAction::setProcessFactory(function (array $arguments, string $cwd, ?array $environment) use (&$requiredPackages): object {
        $requiredPackages[] = $arguments;

        return new class
        {
            public function disableOutput(): self
            {
                return $this;
            }

            public function setTimeout(int $timeout): void
            {
                //
            }

            public function run(?callable $callback = null): void
            {
                if ($callback !== null) {
                    $callback(Process::OUT, 'composer require completed');
                }
            }

            public function getErrorOutput(): string
            {
                return '';
            }

            public function getOutput(): string
            {
                return 'composer require completed';
            }

            public function isSuccessful(): bool
            {
                return true;
            }
        };
    });

    BuildExtensionOperationsSummaryAction::run();

    expect($requiredPackages)->toBe([]);
});

it('alerts when composer exposes a different extension version than the capell record', function (): void {
    registerOperationsSummaryManifest('vendor/version-drift', [
        'displayName' => 'Version Drift',
        'version' => '2.0.0',
    ]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return true;
        }

        public function version(string $composerName): string
        {
            return '2.0.0';
        }
    });

    CapellExtension::query()->create([
        'composer_name' => 'vendor/version-drift',
        'name' => 'Version Drift',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/version-drift');
    $alert = $package?->healthAlerts[0] ?? null;

    expect($package)->not->toBeNull()
        ->and($package->needsAttention)->toBeTrue()
        ->and($alert?->message)->toContain('different from the version Capell last recorded');

    test()->actingAsAdmin();
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain('Version Drift needs attention', 'different from the version Capell last recorded', 'Ask your developer to repair this extension')
        ->not->toContain('Check its licence and activation in Marketplace');

    // The command and Composer package name are for developers, so they sit behind the disclosure only.
    $plain = preg_replace('#<details\b.*?</details>#s', '', $html);
    $disclosure = preg_match('#<details\b.*?</details>#s', $html, $matches) === 1 ? $matches[0] : '';
    expect($plain)->not->toContain('artisan')
        ->and($plain)->not->toContain('needs attention: vendor/version-drift')
        ->and($disclosure)->toContain(__('capell-admin::dashboard.extension_developer_detail'), 'php artisan capell:extensions:repair-composer-drift vendor/version-drift');

    $widget = Livewire::test(ExtensionHealthFilamentWidget::class)->html();
    $widgetPlain = preg_replace('#<details\b.*?</details>#s', '', $widget);

    expect($widget)->toContain('Ask your developer to repair this extension', __('capell-admin::dashboard.extension_developer_detail'), 'repair-composer-drift vendor/version-drift')
        ->and($widgetPlain)->not->toContain('artisan');

    // Someone who cannot manage extensions gets the plain explanation without the developer detail.
    test()->actingAsUser();
    $limited = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();

    expect($limited)->toContain('Version Drift needs attention', 'Ask your developer to repair this extension')
        ->not->toContain('<details')
        ->not->toContain(__('capell-admin::dashboard.extension_developer_detail'))
        ->not->toContain('repair-composer-drift');
});

it('names an unnamed drifting extension neutrally and keeps its package name for developers', function (): void {
    registerOperationsSummaryManifest('vendor/unnamed-drift', ['version' => '2.0.0']);
    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return true;
        }

        public function version(string $composerName): string
        {
            return '2.0.0';
        }
    });
    CapellExtension::query()->create([
        'composer_name' => 'vendor/unnamed-drift',
        'name' => '',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $alert = BuildExtensionOperationsSummaryAction::run()->package('vendor/unnamed-drift')?->healthAlerts[0] ?? null;

    expect($alert?->message)->toStartWith(__('capell-admin::dashboard.extension_unnamed') . ' needs attention')
        ->not->toContain('vendor/unnamed-drift')
        ->and($alert?->developerDetail)->toContain('vendor/unnamed-drift');
});

it('records successful composer drift repair metadata and clears extension caches', function (): void {
    registerOperationsSummaryManifest('vendor/repairable-extension', [
        'displayName' => 'Repairable Extension',
        'version' => '1.0.0',
    ]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return false;
        }
    });

    CapellExtension::query()->create([
        'composer_name' => 'vendor/repairable-extension',
        'name' => 'Repairable Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $requiredPackages = [];

    RequirePackageAction::setProcessFactory(function (array $arguments, string $cwd, ?array $environment) use (&$requiredPackages): object {
        $requiredPackages[] = $arguments;

        return new class
        {
            public function disableOutput(): self
            {
                return $this;
            }

            public function setTimeout(int $timeout): void
            {
                //
            }

            public function run(?callable $callback = null): void
            {
                if ($callback !== null) {
                    $callback(Process::OUT, 'composer require completed');
                }
            }

            public function getErrorOutput(): string
            {
                return '';
            }

            public function getOutput(): string
            {
                return 'composer require completed';
            }

            public function isSuccessful(): bool
            {
                return true;
            }
        };
    });

    $results = RepairComposerDriftAction::run('vendor/repairable-extension');
    $extension = CapellExtension::query()->where('composer_name', 'vendor/repairable-extension')->firstOrFail();

    expect($requiredPackages)->toBe([
        [...capellComposerArgv(), 'require', 'vendor/repairable-extension', '--no-plugins'],
    ])
        ->and($results[0]['status'] ?? null)->toBe('success')
        ->and($extension->metadata[ComposerDriftMetadata::LAST_DETECTED_REASON] ?? null)->toBe('composer_unavailable')
        ->and($extension->metadata[ComposerDriftMetadata::LAST_REPAIR_STATUS] ?? null)->toBe('success')
        ->and($extension->metadata[ComposerDriftMetadata::LAST_REPAIR_MESSAGE] ?? null)->toContain('installed successfully');
});

it('records failed composer drift repair metadata without throwing silently', function (): void {
    registerOperationsSummaryManifest('vendor/failing-repair-extension', [
        'displayName' => 'Failing Repair Extension',
        'version' => '1.0.0',
    ]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return false;
        }
    });

    CapellExtension::query()->create([
        'composer_name' => 'vendor/failing-repair-extension',
        'name' => 'Failing Repair Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    RequirePackageAction::setProcessFactory(fn (): object => new class
    {
        public function disableOutput(): self
        {
            return $this;
        }

        public function setTimeout(int $timeout): void
        {
            //
        }

        public function run(?callable $callback = null): void
        {
            if ($callback !== null) {
                $callback(Process::ERR, 'composer failed');
            }
        }

        public function getErrorOutput(): string
        {
            return 'composer failed';
        }

        public function getOutput(): string
        {
            return '';
        }

        public function isSuccessful(): bool
        {
            return false;
        }
    });

    $results = RepairComposerDriftAction::run('vendor/failing-repair-extension');
    $extension = CapellExtension::query()->where('composer_name', 'vendor/failing-repair-extension')->firstOrFail();

    expect($results[0]['status'] ?? null)->toBe('failed')
        ->and($results[0]['message'] ?? null)->toContain('composer failed')
        ->and($extension->metadata[ComposerDriftMetadata::LAST_REPAIR_STATUS] ?? null)->toBe('failed')
        ->and($extension->metadata[ComposerDriftMetadata::LAST_REPAIR_MESSAGE] ?? null)->toContain('composer failed');
});

it('does not run all-package composer drift repair when the command config gate is disabled', function (): void {
    config()->set('capell-admin.extensions.composer_drift.auto_fix', false);

    $requiredPackages = [];
    RequirePackageAction::setProcessFactory(function (array $arguments) use (&$requiredPackages): object {
        $requiredPackages[] = $arguments;

        return new class
        {
            public function disableOutput(): self
            {
                return $this;
            }

            public function setTimeout(int $timeout): void
            {
                //
            }

            public function run(?callable $callback = null): void
            {
                if ($callback !== null) {
                    $callback(Process::OUT, 'composer require completed');
                }
            }

            public function getErrorOutput(): string
            {
                return '';
            }

            public function getOutput(): string
            {
                return 'composer require completed';
            }

            public function isSuccessful(): bool
            {
                return true;
            }
        };
    });

    artisanCommand('capell:extensions:repair-composer-drift --all')
        ->expectsOutput('Composer drift auto-repair is disabled. Set CAPELL_EXTENSIONS_COMPOSER_DRIFT_AUTO_FIX=true or pass --force.')
        ->assertSuccessful();

    expect($requiredPackages)->toBe([]);
});

it('repairs an explicit composer drift package from the command when the config gate is disabled', function (): void {
    config()->set('capell-admin.extensions.composer_drift.auto_fix', false);

    registerOperationsSummaryManifest('vendor/explicit-repair-extension', [
        'displayName' => 'Explicit Repair Extension',
        'version' => '1.0.0',
    ]);

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return false;
        }
    });

    CapellExtension::query()->create([
        'composer_name' => 'vendor/explicit-repair-extension',
        'name' => 'Explicit Repair Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    $requiredPackages = [];

    RequirePackageAction::setProcessFactory(function (array $arguments) use (&$requiredPackages): object {
        $requiredPackages[] = $arguments;

        return new class
        {
            public function disableOutput(): self
            {
                return $this;
            }

            public function setTimeout(int $timeout): void
            {
                //
            }

            public function run(?callable $callback = null): void
            {
                if ($callback !== null) {
                    $callback(Process::OUT, 'composer require completed');
                }
            }

            public function getErrorOutput(): string
            {
                return '';
            }

            public function getOutput(): string
            {
                return 'composer require completed';
            }

            public function isSuccessful(): bool
            {
                return true;
            }
        };
    });

    artisanCommand('capell:extensions:repair-composer-drift vendor/explicit-repair-extension')
        ->expectsOutputToContain('[success] vendor/explicit-repair-extension')
        ->assertSuccessful();

    expect($requiredPackages)->toBe([
        [...capellComposerArgv(), 'require', 'vendor/explicit-repair-extension', '--no-plugins'],
    ]);
});

it('builds an operations summary from manifests, extension records, health alerts, and safe management links', function (): void {
    test()->actingAsAdmin();

    Permission::create(['name' => 'View:EditorialTools', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:EditorialTools');

    Route::get('/admin/editorial-tools', fn (): string => 'editorial')->name('capell.admin.editorial-tools');
    Route::getRoutes()->refreshNameLookups();

    registerOperationsSummaryManifest('vendor/editorial-tools', [
        'displayName' => 'Editorial Tools',
        'version' => '1.0.0',
        'product' => ['group' => 'Publishing', 'tier' => 'premium', 'bundle' => 'publishing'],
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['missing_editorial_tables']],
        'commercial' => [
            'proposedLicense' => 'paid',
            'requestedCertification' => 'first-party',
            'supportPolicy' => 'priority',
            'privateDocsRequested' => true,
        ],
        'contributes' => [
            [
                'type' => 'admin-page',
                'class' => 'Vendor\\EditorialTools\\Pages\\EditorialToolsPage',
                'label' => 'Editorial tools',
                'permission' => 'View:EditorialTools',
                'managementRoute' => 'capell.admin.editorial-tools',
            ],
            [
                'type' => 'dashboard-widget',
                'class' => 'Vendor\\EditorialTools\\Widgets\\EditorialQueueWidget',
                'surface' => 'admin',
            ],
        ],
    ]);

    registerOperationsSummaryManifest('vendor/blocked-commerce', [
        'displayName' => 'Blocked Commerce',
        'version' => '1.0.0',
        'product' => ['group' => 'Commerce', 'tier' => 'premium', 'bundle' => 'commerce'],
        'commercial' => [
            'proposedLicense' => 'paid',
            'requestedCertification' => 'community',
            'supportPolicy' => 'standard',
            'privateDocsRequested' => false,
        ],
    ]);

    registerOperationsSummaryManifest('vendor/free-tools', [
        'displayName' => 'Free Tools',
        'version' => '1.0.0',
    ]);

    CapellExtension::query()->create([
        'composer_name' => 'vendor/editorial-tools',
        'name' => 'Editorial Tools',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => [
            'latest_version' => '1.2.0',
            'certification_status' => 'first-party',
        ],
    ]);

    CapellExtension::query()->create([
        'composer_name' => 'vendor/blocked-commerce',
        'name' => 'Blocked Commerce',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'is_paid_marketplace_extension' => true,
        'marketplace_runtime_status' => 'revoked',
        'marketplace_runtime_allowed' => false,
    ]);

    ExtensionHealthAlert::query()->create([
        'alert_id' => 'alert_editorial_critical',
        'source' => 'marketplace',
        'composer_name' => 'vendor/editorial-tools',
        'severity' => ExtensionHealthAlertSeverity::Critical,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Critical security advisory',
        'message' => 'Upgrade editorial tools immediately.',
        'required_action' => 'upgrade',
        'runtime_disabled' => false,
        'protected_actions_blocked' => true,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $counts = resolve(BuildExtensionOperationsSummaryAction::class)->navigationCounts();
    expect($counts)->toBe(['unhealthy' => $summary->needsAttentionCount, 'blocked' => $summary->blockedCount]);
    $editorialPackage = $summary->package('vendor/editorial-tools');
    $blockedPackage = $summary->package('vendor/blocked-commerce');

    expect($summary->installedCount)->toBe(2)
        ->and($summary->uninstalledCount)->toBe(1)
        ->and($summary->availableCount)->toBe(3)
        ->and($summary->blockedCount)->toBe(1)
        ->and($summary->updatesCount)->toBe(1)
        ->and($summary->needsAttentionCount)->toBe(2)
        ->and($editorialPackage['contributionCount'] ?? null)->toBe(2)
        ->and($editorialPackage['latestVersion'] ?? null)->toBe('1.2.0')
        ->and($editorialPackage['missingRequiredTables'] ?? [])->toBe(['missing_editorial_tables'])
        ->and($editorialPackage['healthState'] ?? null)->toBe('critical')
        ->and(str_contains((string) ($editorialPackage['managementEntries'][0]['url'] ?? ''), '/admin/editorial-tools'))->toBeTrue()
        ->and($blockedPackage['runtimeStatus'] ?? null)->toBe('revoked')
        ->and($blockedPackage['blocked'] ?? null)->toBeTrue()
        ->and($blockedPackage['premiumMissingMarketplaceAccount'] ?? null)->toBeTrue();
});

it('builds extension operation cards with safe image, management, and alert fallbacks', function (): void {
    config([
        'capell-marketplace.marketplace.web_url' => null,
        'capell.marketplace_web_url' => 'https://capell-test.app',
    ]);

    Route::get('/admin/visual-extension/{tab}', fn (string $tab): string => $tab)->name('capell.admin.visual-extension');
    Route::getRoutes()->refreshNameLookups();

    registerOperationsSummaryManifest('vendor/visual-extension', [
        'displayName' => 'Visual Extension',
        'version' => '1.0.0',
        'product' => ['group' => '', 'tier' => 'free', 'bundle' => null],
        'marketplace' => [
            'screenshots' => [
                [
                    'path' => '',
                    'alt' => 'Blank screenshot should be ignored',
                    'caption' => 'Blank screenshot',
                ],
                [
                    'path' => 'https://cdn.example.test/visual-extension.jpg',
                    'alt' => 'Remote screenshot',
                    'caption' => 'Remote screenshot',
                ],
                [
                    'path' => 'images/visual-extension.jpg',
                    'alt' => 'Marketplace screenshot',
                    'caption' => 'Marketplace screenshot',
                ],
            ],
        ],
        'contributes' => [
            [
                'type' => 'admin-page',
                'pageClass' => ExtensionOperationsSummaryAccessiblePage::class,
                'pageParameters' => [
                    'tab' => 'settings',
                    'numeric' => 12,
                    'ignored' => ['nested'],
                ],
            ],
            [
                'type' => 'admin-page',
                'label' => 'Hidden page',
                'pageClass' => ExtensionOperationsSummaryInaccessiblePage::class,
            ],
            [
                'type' => 'admin-page',
                'label' => 'Denied route',
                'permission' => 'View:DeniedRoute',
                'managementRoute' => 'capell.admin.visual-extension',
                'routeParameters' => ['tab' => 'denied'],
            ],
            [
                'type' => 'admin-page',
                'labelKey' => 'capell-admin::navigation.settings',
                'managementRoute' => 'capell.admin.visual-extension',
                'routeParameters' => [
                    'tab' => 'overview',
                    'ignored' => ['nested'],
                ],
            ],
        ],
    ]);

    CapellCore::getPackage('vendor/visual-extension')->previewImageUrl = '/package-card.jpg';

    CapellExtension::query()->create([
        'composer_name' => 'vendor/visual-extension',
        'name' => 'Visual Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => [
            'certification_status' => 'first party',
            'product_group' => '',
        ],
    ]);

    ExtensionHealthAlert::query()->create([
        'alert_id' => 'visual_info',
        'source' => 'marketplace',
        'composer_name' => 'vendor/visual-extension',
        'severity' => ExtensionHealthAlertSeverity::Info,
        'category' => ExtensionHealthAlertCategory::Package,
        'title' => 'Informational notice',
        'message' => 'Review the visual extension configuration.',
        'required_action' => 'review',
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'visual-signature',
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/visual-extension');

    expect($package)->not->toBeNull()
        ->and($package->imageUrl)->toBe('/package-card.jpg')
        ->and($package->imageUrls)->toContain(
            '/package-card.jpg',
            'https://cdn.example.test/visual-extension.jpg',
            'https://capell-test.app/images/visual-extension.jpg',
        )
        ->and($package->healthState)->toBe('info')
        ->and($package->certification)->toBe('first-party')
        ->and($package->productGroup)->toBe('Other')
        ->and($package->managementEntries)->toHaveCount(2)
        ->and($package->managementEntries[0]['label'])->toBe('Admin Page')
        ->and($package->managementEntries[0]['url'])->toContain('tab=settings', 'numeric=12')
        ->and($package->managementEntries[1]['url'])->toContain('/admin/visual-extension/overview')
        ->and($package->healthAlerts[0]->managementUrl)->toBe($package->managementEntries[0]['url'])
        ->and($summary->alerts[0]->managementLabel)->toBe('Admin Page');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function registerOperationsSummaryManifest(string $packageName, array $overrides = []): void
{
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $packageName,
        surfaces: ['admin'],
        overrides: $overrides,
    ));

    /** @var CapellPackageRegistry $registry */
    $registry = resolve(CapellPackageRegistry::class);
    $registry->fill([
        ...$registry->all(),
        $manifest->name => $manifest,
    ]);

    CapellCore::registerManifestPackage($manifest);
}

it('counts only extensions an operator must fix as needing attention, and says why', function (): void {
    test()->actingAsAdmin();

    $installedExtension = function (string $packageName, array $attributes = []): void {
        CapellExtension::query()->create([
            'composer_name' => $packageName,
            'name' => str($packageName)->afterLast('/')->headline()->toString(),
            'version' => '1.0.0',
            'status' => ExtensionStatusEnum::Enabled,
            'installed_at' => now(),
            ...$attributes,
        ]);
    };

    registerOperationsSummaryManifest('vendor/update-only', ['version' => '1.0.0']);
    $installedExtension('vendor/update-only', ['metadata' => ['latest_version' => '1.1.0']]);

    registerOperationsSummaryManifest('vendor/info-only', ['version' => '1.0.0']);
    $installedExtension('vendor/info-only');
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'alert_info_only',
        'source' => 'marketplace',
        'composer_name' => 'vendor/info-only',
        'severity' => ExtensionHealthAlertSeverity::Info,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'New release notes',
        'message' => 'Release notes are available.',
        'required_action' => 'none',
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    registerOperationsSummaryManifest('vendor/premium-unconnected', [
        'version' => '1.0.0',
        'product' => ['group' => 'Commerce', 'tier' => 'premium', 'bundle' => 'commerce'],
    ]);
    $installedExtension('vendor/premium-unconnected');

    registerOperationsSummaryManifest('vendor/not-installed-tables', [
        'version' => '1.0.0',
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['not_installed_tables']],
    ]);

    registerOperationsSummaryManifest('vendor/missing-tables', [
        'version' => '1.0.0',
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['missing_installed_tables']],
    ]);
    $installedExtension('vendor/missing-tables');

    registerOperationsSummaryManifest('vendor/warned', ['version' => '1.0.0']);
    $installedExtension('vendor/warned');
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'alert_warned',
        'source' => 'marketplace',
        'composer_name' => 'vendor/warned',
        'severity' => ExtensionHealthAlertSeverity::Warning,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Advisory',
        'message' => 'Upgrade soon.',
        'required_action' => 'upgrade',
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    registerOperationsSummaryManifest('vendor/advisory', ['version' => '1.0.0']);
    $installedExtension('vendor/advisory');
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'advisory_without_action',
        'source' => 'marketplace',
        'composer_name' => 'vendor/advisory',
        'severity' => ExtensionHealthAlertSeverity::Warning,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Advisory only',
        'message' => 'No action is required.',
        'required_action' => null,
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    registerOperationsSummaryManifest('vendor/support-fault', [
        'version' => '1.0.0',
        'visibility' => 'support',
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['missing_support_table']],
    ]);
    $installedExtension('vendor/support-fault');

    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = fn (string $name): ExtensionOperationPackageData => $summary->package($name) ?? throw new RuntimeException($name);

    expect($package('vendor/advisory')->needsAttention)->toBeFalse()
        ->and($package('vendor/advisory')->healthState)->toBe('info')
        ->and($package('vendor/update-only')->needsAttention)->toBeFalse()
        ->and($package('vendor/update-only')->updateAvailable)->toBeTrue()
        ->and($package('vendor/info-only')->needsAttention)->toBeFalse()
        ->and($package('vendor/info-only')->healthState)->toBe('info')
        ->and($package('vendor/premium-unconnected')->premiumMissingMarketplaceAccount)->toBeTrue()
        ->and($package('vendor/premium-unconnected')->needsAttention)->toBeFalse()
        ->and($package('vendor/not-installed-tables')->installed)->toBeFalse()
        ->and($package('vendor/not-installed-tables')->needsAttention)->toBeFalse()
        ->and($package('vendor/not-installed-tables')->healthState)->toBe('ok')
        ->and($package('vendor/missing-tables')->needsAttention)->toBeTrue()
        ->and($package('vendor/missing-tables')->attentionReasons)->toBe([ExtensionAttentionReason::MissingTables])
        ->and($package('vendor/warned')->needsAttention)->toBeTrue()
        ->and($package('vendor/warned')->attentionReasons)->toBe([ExtensionAttentionReason::WarningAlert])
        ->and($package('vendor/warned')->toRecord()['attentionReasons'])->toBe([__('capell-admin::generic.extension_attention_reason_warning_alert')])
        ->and($summary->needsAttentionCount)->toBe(2)
        ->and($summary->unhealthyCount)->toBe(2)
        ->and($summary->updatesCount)->toBe(1)
        ->and(ExtensionsPage::getNavigationBadge())->toBe('2');
});

it('excludes hidden support packages from every summary and the navigation badge', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/hidden-blocked', [
        'version' => '1.0.0', 'visibility' => 'support',
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['hidden_missing_table']],
    ]);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/hidden-blocked', 'name' => 'Hidden', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now(),
        'is_paid_marketplace_extension' => true, 'marketplace_runtime_status' => 'revoked',
        'marketplace_runtime_allowed' => false, 'metadata' => ['latest_version' => '2.0.0'],
    ]);

    $summary = BuildExtensionOperationsSummaryAction::run();
    expect($summary->blockedCount)->toBe(0)
        ->and($summary->package('vendor/hidden-blocked'))->toBeNull()
        ->and($summary->packages)->toBeEmpty()
        ->and($summary->alerts)->toBeEmpty()
        ->and($summary->needsAttentionCount)->toBe(0)
        ->and($summary->unhealthyCount)->toBe(0)
        ->and($summary->updatesCount)->toBe(0)
        ->and($summary->installedCount)->toBe(0)
        ->and($summary->uninstalledCount)->toBe(0)
        ->and($summary->availableCount)->toBe(0)
        ->and(ExtensionsPage::getNavigationBadge())->toBeNull()
        ->and(ExtensionsPage::getNavigationBadgeColor())->toBe('warning');
});

it('explains a disallowed Marketplace runtime even when its activation status is active', function (): void {
    registerOperationsSummaryManifest('vendor/disallowed-active', ['version' => '1.0.0']);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/disallowed-active', 'name' => 'Disallowed', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now(),
        'is_paid_marketplace_extension' => true, 'marketplace_runtime_status' => 'active',
        'marketplace_runtime_allowed' => false,
    ]);
    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/disallowed-active');
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain('Check its licence and activation in Marketplace');
});

it('counts actionable informational alerts in health and navigation', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/info-blocked', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/info-blocked', 'name' => 'Info blocked', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'info-blocked', 'source' => 'marketplace', 'composer_name' => 'vendor/info-blocked',
        'severity' => ExtensionHealthAlertSeverity::Info, 'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Notice', 'message' => 'A notice.', 'required_action' => 'review',
        'runtime_disabled' => true, 'protected_actions_blocked' => false, 'issued_at' => now(), 'signature' => 'test',
    ]);
    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/info-blocked');
    expect($package->needsAttention)->toBeTrue()
        ->and($package->healthState)->toBe('info')
        ->and($package->attentionReasons)->not->toBeEmpty()
        ->and($summary->needsAttentionCount)->toBe(1)
        ->and(ExtensionsPage::getNavigationBadge())->toBe('1');
});

it('explains a deliberately disabled extension without calling it composer drift', function (): void {
    registerOperationsSummaryManifest('vendor/disabled', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/disabled', 'name' => 'Disabled', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Disabled, 'installed_at' => now()]);
    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/disabled');
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($package->runtimeStatus)->toBe('disabled')
        ->and($html)->toContain('Re-enable')
        ->and($html)->not->toContain('Composer drift')
        ->and($package->attentionReasons)->not->toContain(ExtensionAttentionReason::ComposerDrift);
});

it('shows recovery guidance for a blocked alert without a required action', function (): void {
    registerOperationsSummaryManifest('vendor/blocked-alert', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/blocked-alert', 'name' => 'Blocked alert', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    ExtensionHealthAlert::query()->create([
        'alert_id' => 'blocked-alert', 'source' => 'marketplace', 'composer_name' => 'vendor/blocked-alert',
        'severity' => ExtensionHealthAlertSeverity::Warning, 'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Notice', 'message' => 'A notice.', 'required_action' => null,
        'runtime_disabled' => false, 'protected_actions_blocked' => true, 'issued_at' => now(), 'signature' => 'test',
    ]);
    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/blocked-alert');
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain('Protected actions are blocked')->toContain('administrator');
});

it('counts a failed lifecycle without describing composer drift', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/failed-lifecycle', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/failed-lifecycle', 'name' => 'Failed', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Failed, 'installed_at' => now()]);
    $summary = BuildExtensionOperationsSummaryAction::run();
    $package = $summary->package('vendor/failed-lifecycle');
    expect($package->needsAttention)->toBeTrue()
        ->and(collect($package->attentionReasons)->pluck('value')->all())->toContain('failed_lifecycle')->not->toContain('composer_drift')
        ->and($summary->needsAttentionCount)->toBe(1)
        ->and(ExtensionsPage::getNavigationBadge())->toBe('1');
});

it('shows a failing health provider on the dashboard', function (): void {
    registerOperationsSummaryManifest('vendor/provider-failure', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/provider-failure', 'name' => 'Provider failure', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    app()->instance('testing.failing-health-provider', new class implements ExtensionHealthProvider
    {
        public function alerts(ExtensionOperationPackageData $package): array
        {
            throw new RuntimeException('Health check failed');
        }
    });
    app()->tag(['testing.failing-health-provider'], ExtensionHealthProvider::TAG);

    $alerts = new ExtensionHealthFilamentWidget()->alerts();
    $alert = collect($alerts)->firstWhere('packageName', 'vendor/provider-failure');
    expect($alert)->not->toBeNull()
        ->and($alert?->recoveryAction())->not->toBeEmpty();
});

it('explains both a disabled lifecycle and a revoked runtime', function (): void {
    registerOperationsSummaryManifest('vendor/disabled-revoked', ['version' => '1.0.0']);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/disabled-revoked', 'name' => 'Disabled revoked', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Disabled, 'installed_at' => now(),
        'is_paid_marketplace_extension' => true, 'marketplace_runtime_status' => 'revoked', 'marketplace_runtime_allowed' => false,
    ]);
    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/disabled-revoked');
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain(__('capell-admin::generic.extension_runtime_gate_revoked'))
        ->toContain(__('capell-admin::generic.extension_lifecycle_disabled_action'));
});

it('preserves revoked licence recovery in the management table details record', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/disabled-revoked-table', ['version' => '1.0.0']);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/disabled-revoked-table', 'name' => 'Disabled revoked table', 'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Disabled, 'installed_at' => now(),
        'is_paid_marketplace_extension' => true, 'marketplace_runtime_status' => 'revoked', 'marketplace_runtime_allowed' => false,
    ]);

    $record = collect(new ExtensionsPage()->getExtensionsData())->firstWhere('packageName', 'vendor/disabled-revoked-table');
    expect($record)->not->toBeNull();

    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $record])->render();
    expect($html)->toContain(__('capell-admin::generic.extension_runtime_gate_revoked'))
        ->toContain(__('capell-admin::generic.extension_lifecycle_disabled_action'))
        ->not->toContain(__('capell-admin::generic.extension_runtime_gate_unknown'));
});

it('shows readable guidance for marketplace action codes in extension details', function (): void {
    registerOperationsSummaryManifest('vendor/action-codes', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/action-codes', 'name' => 'Action codes', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    foreach (['verify_site_or_buy_licence', 'update_extension', 'unknown_action_code'] as $code) {
        ExtensionHealthAlert::query()->create([
            'alert_id' => $code, 'source' => 'marketplace', 'composer_name' => 'vendor/action-codes',
            'severity' => ExtensionHealthAlertSeverity::Warning, 'category' => ExtensionHealthAlertCategory::Security,
            'title' => 'Notice', 'message' => 'A notice.', 'required_action' => $code,
            'runtime_disabled' => false, 'protected_actions_blocked' => false, 'issued_at' => now(), 'signature' => 'test',
        ]);
    }

    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/action-codes');
    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    expect($html)->toContain('Verify this site or buy a licence in Marketplace')
        ->toContain('Update the extension')
        ->toContain('Review this alert and contact the extension provider')
        ->not->toContain('verify_site_or_buy_licence')->not->toContain('unknown_action_code');
});

it('shows a provider-raised alert in the summary and details, and names the extension and recovery action in the widget', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/provider-alert', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/provider-alert', 'name' => 'Provider Alert Pack', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    app()->instance('testing.provider-alert-provider', new class implements ExtensionHealthProvider
    {
        public function alerts(ExtensionOperationPackageData $package): array
        {
            return $package->packageName === 'vendor/provider-alert'
                ? [new ExtensionHealthAlertData(
                    id: 'provider-alert-1',
                    packageName: $package->packageName,
                    severity: 'warning',
                    category: 'provider',
                    title: 'Search index is behind',
                    message: 'The search index has not been rebuilt for two days.',
                    requiredAction: 'update_extension',
                )]
                : [];
        }
    });
    app()->tag(['testing.provider-alert-provider'], ExtensionHealthProvider::TAG);

    $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/provider-alert');
    $details = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $package->toRecord()])->render();
    $widget = Livewire::test(ExtensionHealthFilamentWidget::class)->html();

    expect(collect($package->healthAlerts)->pluck('id')->all())->toContain('provider-alert-1')
        ->and($details)->toContain('Search index is behind')
        ->and($widget)->toContain('Search index is behind', 'Provider Alert Pack', __('capell-admin::generic.extension_alert_action_update_extension'))
        ->and($widget)->not->toContain('vendor/provider-alert')
        ->and($widget)->not->toContain('update_extension');
});

it('counts a critical provider alert toward needs-attention and the navigation badge, and keeps the raw failure text for developers', function (): void {
    test()->actingAsAdmin();
    registerOperationsSummaryManifest('vendor/provider-critical', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/provider-critical', 'name' => 'Provider Critical', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    registerOperationsSummaryManifest('vendor/provider-throws', ['version' => '1.0.0']);
    CapellExtension::query()->create(['composer_name' => 'vendor/provider-throws', 'name' => 'Provider Throws', 'version' => '1.0.0', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);
    app()->instance('testing.provider-critical-provider', new class implements ExtensionHealthProvider
    {
        public function alerts(ExtensionOperationPackageData $package): array
        {
            throw_if($package->packageName === 'vendor/provider-throws', RuntimeException::class, 'secret stack detail 7731');

            return $package->packageName === 'vendor/provider-critical'
                ? [new ExtensionHealthAlertData(id: 'provider-critical-1', packageName: $package->packageName, severity: 'critical', category: 'provider', title: 'Index is corrupt', message: 'Rebuild the index.', requiredAction: 'review')]
                : [];
        }
    });
    app()->tag(['testing.provider-critical-provider'], ExtensionHealthProvider::TAG);

    $summary = BuildExtensionOperationsSummaryAction::run();
    $critical = $summary->package('vendor/provider-critical');
    $throws = $summary->package('vendor/provider-throws');
    test()->actingAsUser();
    $limited = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $throws->toRecord()])->render();

    expect($critical->needsAttention)->toBeTrue()
        ->and($critical->healthState)->toBe('critical')
        ->and($critical->attentionReasons)->toContain(ExtensionAttentionReason::CriticalAlert)
        ->and($summary->needsAttentionCount)->toBeGreaterThanOrEqual(1)
        ->and(BuildExtensionOperationsSummaryAction::make()->navigationCounts()['unhealthy'])->toBe($summary->needsAttentionCount)
        ->and($limited)->not->toContain('secret stack detail 7731')
        ->and($throws->healthAlerts[0]->developerDetail)->toBe('secret stack detail 7731');
});

it('finds required tables under their configured physical name, so a prefixed or aliased install is not reported as missing tables', function (): void {
    test()->actingAsAdmin();

    CapellExtension::query()->create([
        'composer_name' => 'vendor/aliased-tables',
        'name' => 'Aliased Tables',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    registerOperationsSummaryManifest('vendor/aliased-tables', [
        'version' => '1.0.0',
        'database' => ['migrations' => true, 'settings' => false, 'requiredTables' => ['aliased_widgets']],
    ]);

    config()->set('capell.database.table_aliases.aliased_widgets', 'site_aliased_widgets');
    Schema::create('site_aliased_widgets', function (Blueprint $table): void {
        $table->id();
    });

    try {
        $package = BuildExtensionOperationsSummaryAction::run()->package('vendor/aliased-tables');

        expect($package?->missingRequiredTables)->toBe([])
            ->and($package?->attentionReasons)->not->toContain(ExtensionAttentionReason::MissingTables);
    } finally {
        Schema::dropIfExists('site_aliased_widgets');
    }
});
