<?php

declare(strict_types=1);

use Capell\Marketplace\Data\MarketplaceInstallActorData;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Jobs\ResumeMarketplaceInstallFlowJob;
use Capell\Marketplace\Jobs\SendMarketplaceInstallTelemetryJob;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Models\MarketplaceInstance;
use Capell\Marketplace\Services\MarketplaceClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    // The marketplace only accepts install intents signed by a registered instance.
    MarketplaceInstance::query()->create([
        'instance_id' => '00000000-0000-4000-8000-000000000487',
        'signing_secret_encrypted' => 'telemetry-job-secret',
        'last_heartbeat_at' => now(),
    ]);
});

it('coalesces telemetry dispatches for the same install attempt', function (): void {
    $queue = Queue::fake();

    dispatch(new SendMarketplaceInstallTelemetryJob(42));
    dispatch(new SendMarketplaceInstallTelemetryJob(42));
    dispatch(new SendMarketplaceInstallTelemetryJob(43));

    expect($queue->pushed(SendMarketplaceInstallTelemetryJob::class)->map(static fn (SendMarketplaceInstallTelemetryJob $job): string => $job->uniqueId())->all())
        ->toBe(['42', '43']);
});

it('lands marketplace jobs on the marketplace queue rather than the application default', function (): void {
    config()->set('capell-marketplace.marketplace.operations_queue_connection', 'redis');
    config()->set('capell-marketplace.marketplace.operations_queue', 'capell-operations');

    $telemetry = new SendMarketplaceInstallTelemetryJob(42);
    $resume = new ResumeMarketplaceInstallFlowJob(7, MarketplaceInstallActorData::system());

    expect($telemetry->connection)->toBe('redis')
        ->and($telemetry->queue)->toBe('capell-operations')
        ->and($resume->connection)->toBe('redis')
        ->and($resume->queue)->toBe('capell-operations');
});

it('keeps free install telemetry pending when marketplace is unavailable', function (): void {
    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    $attempt = marketplaceTelemetryAttempt();

    Http::fake([
        'https://marketplace.test/api/extensions/install-intents' => Http::response([
            'message' => 'Marketplace unavailable.',
        ], 503),
    ]);

    new SendMarketplaceInstallTelemetryJob((int) $attempt->getKey())->handle(resolve(MarketplaceClient::class));

    $attempt->refresh();

    expect($attempt->telemetry_status)->toBe('pending')
        ->and($attempt->telemetry_attempted_at)->not->toBeNull()
        ->and($attempt->telemetry_synced_at)->toBeNull()
        ->and($attempt->telemetry_failure)->toContain((string) __('capell-marketplace::marketplace.errors.remote_failure'));
});

it('does not send local user or account email in free install telemetry', function (): void {
    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    $attempt = marketplaceTelemetryAttempt([
        'context' => [
            'instance_id' => 'instance-123',
            'account_id' => 'acct_123',
            'account_email' => 'owner@example.test',
        ],
        'user_email' => 'admin@example.test',
    ]);

    Http::fake([
        'https://marketplace.test/api/extensions/install-intents' => Http::response([], 202),
    ]);

    new SendMarketplaceInstallTelemetryJob((int) $attempt->getKey())->handle(resolve(MarketplaceClient::class));

    Http::assertSent(function ($request): bool {
        $payload = $request->data();

        return $request->url() === 'https://marketplace.test/api/extensions/install-intents'
            && ! array_key_exists('user_email', $payload)
            && ! array_key_exists('account_email', $payload['context'] ?? [])
            && ($payload['context']['account_id'] ?? null) === 'acct_123';
    });
});

it('claims pending telemetry attempts atomically before sending', function (): void {
    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    $attempt = marketplaceTelemetryAttempt(['telemetry_status' => 'syncing']);

    Http::fake();

    new SendMarketplaceInstallTelemetryJob((int) $attempt->getKey())->handle(resolve(MarketplaceClient::class));

    Http::assertNothingSent();
});

/** @param array<string, mixed> $overrides */
function marketplaceTelemetryAttempt(array $overrides = []): MarketplaceInstallAttempt
{
    return MarketplaceInstallAttempt::query()->create([
        'extension_slug' => 'seo-suite',
        'extension_name' => 'SEO Suite',
        'composer_name' => 'capell-app/seo-suite',
        'kind' => 'tool',
        'status' => MarketplaceInstallIntentStatus::CommandFallback,
        'composer_command' => 'composer require capell-app/seo-suite:^1.0.0',
        'version_constraint' => '^1.0.0',
        'requested_options' => ['starter_content' => true],
        'eligibility' => ['state' => 'free_available'],
        'context' => ['connection_state' => 'not_connected'],
        'telemetry_status' => 'pending',
        ...$overrides,
    ]);
}
