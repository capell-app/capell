<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Marketplace\Actions\CompleteMarketplaceInstallFlowAction;
use Capell\Marketplace\Enums\MarketplaceInstallFlowSessionStatus;
use Capell\Marketplace\Models\MarketplaceInstallFlowSession;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config([
        'app.url' => 'http://customer-site.test',
        'capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api/v1',
        'capell-marketplace.marketplace.webhook_secret' => 'fallback-secret',
    ]);

    test()->actingAsAdmin();
    Permission::findOrCreate(ExtensionsPage::MANAGE_PERMISSION, 'web');
    auth()->user()?->givePermissionTo(ExtensionsPage::MANAGE_PERMISSION);
});

it('shows a persistent success notification with queued extensions and support reference', function (): void {
    Bus::fake();

    MarketplaceInstallFlowSession::query()->create([
        'remote_flow_id' => 'mif_notify',
        'contract_version' => 2,
        'status' => MarketplaceInstallFlowSessionStatus::Redirected,
        'selected_extensions' => [
            [
                'slug' => 'premium-seo',
                'composer_name' => 'capell-marketplace/premium-seo',
                'name' => 'Premium SEO',
                'kind' => 'tool',
                'price_cents' => 4900,
            ],
        ],
        'quoted_extensions' => [
            [
                'slug' => 'premium-seo',
                'composer_name' => 'capell-marketplace/premium-seo',
                'name' => 'Premium SEO',
                'kind' => 'tool',
                'price_cents' => 4900,
            ],
        ],
        'quoted_price_cents' => 4900,
        'quoted_currency' => 'usd',
        'state_hash' => hash('sha256', 'state_123'),
        'code_verifier_hash' => hash('sha256', 'verifier_123'),
        'code_verifier_encrypted' => 'verifier_123',
        'approval_url' => 'https://marketplace.test/marketplace/install-flows/mif_notify',
        'return_url' => 'http://customer-site.test/admin/marketplace/install-flow/callback',
        'expires_at' => now()->addMinutes(10),
        'redirected_at' => now(),
    ]);

    Http::fake([
        'https://marketplace.test/api/v1/marketplace/install-flows/exchange' => Http::response([
            'data' => [
                'flow_id' => 'mif_notify',
                'contract_version' => 2,
                'can_install' => true,
                'account' => [
                    'account_id' => 'user_123',
                    'account_name' => 'Ben Johnson',
                    'account_email' => 'ben@example.com',
                    'account_email_verified_at' => now()->toIso8601String(),
                ],
                'instance' => [
                    'instance_id' => '00000000-0000-4000-8000-000000000123',
                    'signing_secret' => 'new-secret',
                ],
                'quote' => [
                    'currency' => 'usd',
                    'price_cents' => 4900,
                    'extensions' => [
                        [
                            'slug' => 'premium-seo',
                            'composer_name' => 'capell-marketplace/premium-seo',
                            'name' => 'Premium SEO',
                            'kind' => 'tool',
                            'price_cents' => 4900,
                        ],
                    ],
                ],
                'entitlements' => [
                    'capell-marketplace/premium-seo' => 123,
                ],
                'eligibility' => [
                    [
                        'composer_name' => 'capell-marketplace/premium-seo',
                        'state' => 'authorized',
                        'can_install' => true,
                    ],
                ],
            ],
        ]),
        'https://marketplace.test/api/v1/extensions/premium-seo' => Http::response([
            'data' => [
                'slug' => 'premium-seo',
                'name' => 'Premium SEO',
                'composer_name' => 'capell-marketplace/premium-seo',
                'kind' => 'tool',
                'price_cents' => 4900,
                'is_paid' => true,
                'latest_version' => '1.2.3',
                'install_eligibility' => [
                    'state' => 'authorized',
                    'can_install' => true,
                    'can_update' => true,
                    'can_run_existing' => true,
                ],
            ],
        ]),
        'https://marketplace.test/api/v1/extensions/premium-seo/install-authorization' => Http::response([
            'data' => [
                'composer_name' => 'capell-marketplace/premium-seo',
                'version_constraint' => '^1.2.3',
                'repository_url' => null,
                'composer_auth' => null,
                'expires_at' => now()->addMinutes(15)->toIso8601String(),
                'metadata' => [
                    'entitlement_id' => 123,
                ],
                'install_eligibility' => [
                    'state' => 'authorized',
                    'can_install' => true,
                    'can_update' => true,
                    'can_run_existing' => true,
                ],
            ],
        ]),
        'https://marketplace.test/api/v1/extensions/install-intents' => Http::response(['data' => ['recorded' => true]], 201),
    ]);

    $this->get('/admin/marketplace/install-flow/callback?flow_id=mif_notify&code=code_123&state=state_123')
        ->assertRedirect('/admin/extensions')
        ->assertSessionHas('capell-marketplace.open-marketplace', true)
        ->assertSessionHas('capell-marketplace.install-flow-completed', true)
        ->assertSessionHas('capell-marketplace.install-flow-support-reference', 'mif_notify')
        ->assertSessionHas('capell-marketplace.affected-composer-names', ['capell-marketplace/premium-seo']);

    Notification::assertNotified(
        Notification::make()
            ->title((string) __('capell-marketplace::marketplace.install_flow.completed_title'))
            ->body((string) __('capell-marketplace::marketplace.install_flow.queued_body', [
                'count' => 1,
                'reference' => 'mif_notify',
            ]))
            ->success()
            ->persistent(),
    );
});

it('shows a safe failed notification with a support reference when callback data is incomplete', function (): void {
    $this->get('/admin/marketplace/install-flow/callback?flow_id=mif_missing')
        ->assertRedirect('/admin/extensions')
        ->assertSessionHas('capell-marketplace.open-marketplace', true);

    Notification::assertNotified(
        Notification::make()
            ->title((string) __('capell-marketplace::marketplace.install_flow.failed_title'))
            ->body((string) __('capell-marketplace::marketplace.install_flow.failed_body', [
                'reference' => 'mif_missing',
            ]))
            ->danger()
            ->persistent(),
    );
});

it('escapes the support reference in rendered failed notifications', function (bool $livewireUpdate): void {
    $flowId = '<b>"x\'</b>';
    $this->get('/admin/marketplace/install-flow/callback?' . http_build_query(['flow_id' => $flowId]))
        ->assertRedirect('/admin/extensions');

    if ($livewireUpdate) {
        Livewire::test(new class extends Component
        {
            public function render(): string
            {
                return '<div></div>';
            }
        })->call('$refresh');
    }

    $notification = FilamentNotificationSnapshots::pull()->sole();
    $html = $notification->toHtml();

    expect((string) $notification->getBody())->toContain(e($flowId))->not->toContain($flowId);
    expect($html)->toContain('&lt;b&gt;', '&lt;/b&gt;')->not->toContain($flowId);
    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    expect($dom->textContent)->toContain($flowId);
    expect($dom->getElementsByTagName('b')->length)->toBe(0);
    expect($notification->getDuration())->toBe('persistent');
})->with(['after redirect' => false, 'after Livewire update' => true]);

it('rejects malformed flow identifiers before completing the flow', function (mixed $flowId): void {
    $spy = bindFakeAction(CompleteMarketplaceInstallFlowAction::class);
    $this->get('/admin/marketplace/install-flow/callback?' . http_build_query([
        'flow_id' => $flowId, 'code' => 'code', 'state' => 'state',
    ]))->assertRedirect('/admin/extensions');

    expect($spy->called)->toBeFalse();
})->with(['<b>"x\'</b>', "mif_va\nlid", '', str_repeat('a', 256), [['mif_array']]]);

it('keeps echoed exchange credentials out of failure records and logs', function (): void {
    $session = MarketplaceInstallFlowSession::query()->create([
        'remote_flow_id' => 'mif_secret', 'contract_version' => 2,
        'status' => MarketplaceInstallFlowSessionStatus::Redirected,
        'selected_extensions' => [], 'state_hash' => hash('sha256', 'private_state'),
        'code_verifier_hash' => hash('sha256', 'private_verifier'),
        'code_verifier_encrypted' => 'private_verifier',
        'approval_url' => 'https://marketplace.test/approve',
        'return_url' => 'http://customer-site.test/admin/marketplace/install-flow/callback',
        'expires_at' => now()->addMinutes(10), 'redirected_at' => now(),
    ]);
    Http::fake(['*' => Http::response(['message' => 'private_state private_verifier'], 422)]);
    $log = Log::spy();
    $this->get('/admin/marketplace/install-flow/callback?flow_id=mif_secret&code=code&state=private_state')->assertRedirect();
    $session->refresh();
    expect($session->last_error)->toBe('remote_failure:422')
        ->and(json_encode($session->transition_log))->not->toContain('private_state')->not->toContain('private_verifier');
    $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        $encoded = json_encode($context, JSON_THROW_ON_ERROR);

        return ! str_contains($encoded, 'private_state') && ! str_contains($encoded, 'private_verifier');
    })->once();
    $log->shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        $encoded = json_encode($context, JSON_THROW_ON_ERROR);

        return ! str_contains($encoded, 'private_state') && ! str_contains($encoded, 'private_verifier');
    })->atLeast()->once();
});

it('blocks marketplace callbacks for users excluded from lockdown', function (): void {
    $allowed = auth()->user();
    $store = resolve(LockdownStore::class);
    $store->activateFor($allowed);
    try {
        test()->actingAsAdmin();
        $this->get('/admin/marketplace/install-flow/callback')->assertStatus(423);
        $this->get('/admin/marketplace/connection/callback')->assertStatus(423);
    } finally {
        $store->deactivate();
    }
});
