<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\BuildExtensionUpdateReadinessAction;
use Capell\Admin\Data\Extensions\ExtensionUpdateReadinessData;
use Capell\Core\Enums\ExtensionAutoUpdatePolicyEnum;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Marketplace\Actions\RunMarketplaceHeartbeatAction;
use Capell\Marketplace\Contracts\MarketplaceInstalledPackageVersionResolver;
use Capell\Marketplace\Data\PhoneHomeResultData;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceOperationType;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Support\MarketplaceWorkerHeartbeat;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    MarketplaceWorkerHeartbeat::forget();
});

it('stops before queueing when the marketplace heartbeat fails', function (): void {
    marketplaceCommandUpdateWaiting('vendor/eligible');
    MarketplaceWorkerHeartbeat::record();
    RunMarketplaceHeartbeatAction::shouldRun()
        ->once()
        ->andReturn(new PhoneHomeResultData(false));

    artisanCommand('capell:marketplace:auto-update')->assertFailed()->run();

    expect(MarketplaceInstallAttempt::query()->count())->toBe(0);
});

it('runs a dry update preview without requiring a fresh worker heartbeat', function (): void {
    marketplaceCommandUpdateWaiting('vendor/eligible');
    RunMarketplaceHeartbeatAction::shouldRun()
        ->once()
        ->andReturn(new PhoneHomeResultData(true));

    artisanCommand('capell:marketplace:auto-update', ['--dry-run' => true])
        ->expectsOutputToContain('vendor/eligible')
        ->assertSuccessful()
        ->run();

    expect(MarketplaceInstallAttempt::query()->count())->toBe(0);
});

it('refuses unattended updates when no worker heartbeat is fresh', function (): void {
    marketplaceCommandUpdateWaiting('vendor/eligible');
    RunMarketplaceHeartbeatAction::shouldRun()
        ->once()
        ->andReturn(new PhoneHomeResultData(true));

    artisanCommand('capell:marketplace:auto-update')->assertFailed()->run();

    expect(MarketplaceInstallAttempt::query()->count())->toBe(0);
});

it('queues the update that is waiting and reports success', function (): void {
    marketplaceCommandUpdateWaiting('vendor/eligible');
    RunMarketplaceHeartbeatAction::shouldRun()
        ->once()
        ->andReturn(new PhoneHomeResultData(true));

    MarketplaceWorkerHeartbeat::record();

    artisanCommand('capell:marketplace:auto-update')->assertSuccessful()->run();

    $attempt = MarketplaceInstallAttempt::query()->sole();

    expect($attempt->composer_name)->toBe('vendor/eligible')
        ->and($attempt->operation)->toBe(MarketplaceOperationType::Update)
        ->and($attempt->status)->toBe(MarketplaceInstallIntentStatus::Queued);
});

it('returns failure when unattended queueing leaves an update skipped', function (): void {
    marketplaceCommandExtension('vendor/blocked');
    fakeMarketplaceCommandReadiness([
        new ExtensionUpdateReadinessData('vendor/blocked', 'patch_ready', '1.0.0', '1.0.1-beta.1'),
    ]);
    MarketplaceWorkerHeartbeat::record();
    RunMarketplaceHeartbeatAction::shouldRun()
        ->once()
        ->andReturn(new PhoneHomeResultData(true));

    artisanCommand('capell:marketplace:auto-update')->assertFailed();
});

function marketplaceCommandExtension(string $composerName): CapellExtension
{
    return CapellExtension::query()->create([
        'composer_name' => $composerName,
        'name' => $composerName,
        'status' => ExtensionStatusEnum::Enabled,
        'auto_update_policy' => ExtensionAutoUpdatePolicyEnum::Patch,
    ]);
}

/** An installed extension with a newer release, as the marketplace lists it. */
function marketplaceCommandUpdateWaiting(string $composerName): void
{
    Queue::fake();
    CapellCore::registerPackage($composerName, version: '1.0.0');
    CapellCore::forcePackageInstalled($composerName);
    app()->instance(MarketplaceInstalledPackageVersionResolver::class, new readonly class implements MarketplaceInstalledPackageVersionResolver
    {
        #[Override]
        public function prettyVersion(string $composerName): string
        {
            return '1.0.0';
        }
    });
    Http::fake(['*extensions/by-composer*' => Http::response(['data' => [[
        'slug' => 'eligible',
        'name' => 'Eligible',
        'composer_name' => $composerName,
        'kind' => 'plugin',
        'price_cents' => 0,
        'is_paid' => false,
        'latest_version' => '1.0.1',
        'install_eligibility' => ['state' => 'authorized', 'can_install' => true, 'can_update' => true, 'can_run_existing' => true],
    ]]])]);
    marketplaceCommandExtension($composerName);
    fakeMarketplaceCommandReadiness([new ExtensionUpdateReadinessData($composerName, 'patch_ready', '1.0.0', '1.0.1')]);
}

/** @param list<ExtensionUpdateReadinessData> $readiness */
function fakeMarketplaceCommandReadiness(array $readiness): void
{
    app()->instance(BuildExtensionUpdateReadinessAction::class, new readonly class($readiness)
    {
        /** @param list<ExtensionUpdateReadinessData> $readiness */
        public function __construct(private array $readiness) {}

        /** @return list<ExtensionUpdateReadinessData> */
        public function handle(): array
        {
            return $this->readiness;
        }
    });
}
