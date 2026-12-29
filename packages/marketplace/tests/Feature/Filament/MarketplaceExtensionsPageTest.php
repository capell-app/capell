<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Core\Models\SiteDomain;
use Capell\Marketplace\Enums\MarketplaceConnectionMode;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Filament\Actions\MarketplaceConnectionFormModel;
use Capell\Marketplace\Filament\Actions\OpenMarketplaceAction;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Models\MarketplaceInstance;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

require_once dirname(__DIR__, 5) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class);

function grantInstalledExtensionsPageAccess(): void
{
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
}

function grantInstalledExtensionsPageManagementAccessForMarketplaceTest(): void
{
    grantInstalledExtensionsPageAccess();

    Permission::create(['name' => ExtensionsPage::MANAGE_PERMISSION, 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo(ExtensionsPage::MANAGE_PERMISSION);
}

function marketplaceExtensionsPageAttempt(array $overrides = []): MarketplaceInstallAttempt
{
    return MarketplaceInstallAttempt::query()->create([
        'composer_name' => 'capell-app/seo-suite',
        'extension_slug' => 'seo-suite',
        'extension_name' => 'SEO Suite',
        'kind' => 'tool',
        'status' => MarketplaceInstallIntentStatus::Queued,
        'composer_command' => 'composer require capell-app/seo-suite:^2.1',
        'version_constraint' => '^2.1',
        'queued_at' => now(),
        ...$overrides,
    ]);
}

it('shows marketplace header actions without the connection alert on the installed extensions page', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionDoesNotExist('browseMarketplace')
        ->assertActionVisible('openMarketplace')
        ->assertActionVisible('marketplaceInstallOperations')
        ->assertActionExists('connectMarketplaceAccount')
        ->assertSee(__('capell-marketplace::marketplace.marketplace.connect_account_button'))
        ->assertSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.status.not_connected.title'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.status.not_connected.body'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.verify_button'));
});

it('keeps the marketplace install operations header action visible when operations exist', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    marketplaceExtensionsPageAttempt(['status' => MarketplaceInstallIntentStatus::Queued]);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionVisible('marketplaceInstallOperations');
});

it('keeps marketplace separate while grouping account and dashboard actions in the extensions header', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    config([
        'capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api',
        'capell-marketplace.marketplace.web_url' => 'https://capell.test',
    ]);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionVisible('openMarketplace')
        ->assertActionExists('connectMarketplaceAccount')
        ->assertActionHasUrl('createMarketplaceAccount', 'https://capell.test/register')
        ->assertActionExists('customiseExtensionsDashboard');
});

it('opens the extensions marketplace as a slide-over with modal context', function (): void {
    $action = OpenMarketplaceAction::make(resolve(MarketplaceConnectionFormModel::class));

    expect($action->isModalSlideOver())->toBeTrue()
        ->and($action->getModalHeading())->toBe(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->and($action->getModalDescription())->toBe(__('capell-marketplace::marketplace.explorer.description'));
});

it('gives the marketplace selection buttons a place in the slide-over footer', function (): void {
    $footer = domXPath(view('capell-marketplace::filament.actions.open-marketplace-footer')->render());
    $buttons = domXPath(view('capell-marketplace::filament.livewire.marketplace-extensions-browser.review-footer')->render());
    $target = domAttribute(domElement($buttons, '//template'), 'x-teleport');

    expect($target)->toStartWith('#')
        ->and(domCount($footer, sprintf('//*[@id="%s"]', substr($target, 1))))->toBe(1);
});

it('links marketplace configuration failures to settings', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    config(['capell-marketplace.marketplace.base_url' => null]);

    expect(view('capell-marketplace::filament.pages.extensions-page-marketplace-status', [
        'marketplaceConnection' => resolve(MarketplaceConnectionFormModel::class),
        'marketplaceConnectionActionsVisible' => true,
    ])->render())
        ->toContain('data-capell-marketplace-settings-link')
        ->toContain(SettingsPage::getUrl());
});

it('shows the installed extensions marketplace action after account connection is fully ready', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-connected-open-marketplace',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'account_email' => 'ben@example.com',
        'account_email_verified_at' => now(),
        'last_heartbeat_at' => now(),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionVisible('openMarketplace')
        ->assertSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.connect_account_button'));
});

it('shows the installed extensions marketplace alert without manage buttons to view-only users', function (): void {
    grantInstalledExtensionsPageAccess();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.connect_account_button'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.create_challenge_button'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.approve_verify_button'));
});

it('does not lead account-linked setup back into local domain validation', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    SiteDomain::factory()->createOne(['domain' => 'example.com']);

    MarketplaceInstance::query()->create([
        'instance_id' => '11111111-1111-4111-a111-111111111111',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'last_heartbeat_at' => now(),
    ]);

    $content = view('capell-marketplace::filament.pages.extensions-page-marketplace-status', [
        'marketplaceConnection' => resolve(MarketplaceConnectionFormModel::class),
        'marketplaceConnectionActionsVisible' => true,
        'marketplaceConnectionButtonsVisible' => true,
        'marketplaceConnectionDetailsVisible' => true,
    ])->render();

    expect($content)
        ->toContain(__('capell-marketplace::marketplace.marketplace.status.connected.title'))
        ->not->toContain(__('capell-marketplace::marketplace.marketplace.create_challenge_button'));
});

it('auto-opens marketplace from the installed extensions page after account callback', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    SiteDomain::factory()->createOne(['domain' => 'example.com']);

    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-account-callback',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'account_email' => 'ben@example.com',
        'account_email_verified_at' => now(),
        'last_heartbeat_at' => now(),
    ]);

    session()->flash('capell-marketplace.open-marketplace', true);

    // Only an element that runs by itself opens it; the page always listens for the button.
    $opensItself = '//*[contains(@x-init, "mountAction(\'openMarketplace\')")]';
    $page = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertDontSee(__('capell-marketplace::marketplace.marketplace.connect_account_button'));

    expect(domCount(domXPath($page->html()), $opensItself))->toBe(1);

    session()->forget('capell-marketplace.open-marketplace');

    expect(domCount(domXPath(Livewire::test(ExtensionsPage::class)->html()), $opensItself))->toBe(0);
});

it('can mount the installed extensions marketplace action after account connection', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Http::fake([
        'https://marketplace.test/api/extensions*' => Http::response([
            'data' => [],
            'links' => ['next' => null],
        ]),
    ]);

    SiteDomain::factory()->createOne(['domain' => 'example.com']);

    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-mount-domain-validation',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'last_heartbeat_at' => now(),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->assertActionVisible('openMarketplace')
        ->mountAction('openMarketplace')
        ->assertSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertMountedActionModalSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertMountedActionModalDontSee('capell-marketplace::generic.extensions_marketplace')
        ->assertMountedActionModalSee(__('capell-marketplace::marketplace.filters.loading_heading'));
});

it('renders the marketplace page through the same marketplace browser backend', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Http::fake([
        'https://marketplace.test/api/extensions*' => Http::response([
            'data' => [],
            'links' => ['next' => null],
        ]),
    ]);

    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-marketplace-page-browser',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'last_heartbeat_at' => now(),
    ]);

    Livewire::test(MarketplacePage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-marketplace::marketplace.page.heading'))
        ->assertSee(__('capell-marketplace::marketplace.filters.loading_heading'));
});

it('serves the marketplace page over the admin route', function (): void {
    $this->withoutVite();

    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Http::fake([
        'https://marketplace.test/api/extensions*' => Http::response([
            'data' => [],
            'links' => ['next' => null],
        ]),
    ]);

    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-marketplace-page-route',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'last_heartbeat_at' => now(),
    ]);

    $this->get(MarketplacePage::getUrl())
        ->assertSuccessful()
        ->assertSee('id="capell-marketplace-browser-modal-footer"', false)
        ->assertSee(__('capell-marketplace::marketplace.page.heading'));
});

it('opens marketplace from an installed extensions search', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Http::fake([
        'https://marketplace.test/api/extensions*' => Http::response([
            'data' => [],
            'links' => ['next' => null],
        ]),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->set('tableFilters.extension_filters.search', 'seo suite')
        ->mountAction(OpenMarketplaceAction::name())
        ->assertMountedActionModalSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertMountedActionModalSee('seo suite');
});

it('opens marketplace from the installed extensions empty state action with the filter search', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Http::fake([
        'https://marketplace.test/api/extensions*' => Http::response([
            'data' => [],
            'links' => ['next' => null],
        ]),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->set('tableFilters.extension_filters.search', 'seo suite')
        ->mountTableAction(OpenMarketplaceAction::name())
        ->assertMountedActionModalSee(__('capell-marketplace::marketplace.marketplace.extensions_marketplace'))
        ->assertMountedActionModalSee('seo suite');
});

it('redirects extension managers to the Capell account approval URL from the installed extensions alert', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config([
        'app.url' => 'http://customer-site.test',
        'capell-marketplace.marketplace.base_url' => 'https://capell.test/api/v1',
    ]);

    Http::fake([
        'https://capell.test/api/v1/marketplace/connections' => Http::response([
            'data' => [
                'connection_session_id' => 'mcs_123',
                'approval_url' => 'https://capell.test/marketplace/connect/mcs_123',
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ],
        ], 201),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->mountAction('connectMarketplaceAccount')
        ->assertRedirect('https://capell.test/marketplace/connect/mcs_123');
});

it('redirects extension managers to the Capell account approval URL from the Marketplace page banner', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config([
        'app.url' => 'http://customer-site.test',
        'capell-marketplace.marketplace.base_url' => 'https://capell.test/api/v1',
    ]);

    Http::fake([
        'https://capell.test/api/v1/marketplace/connections' => Http::response([
            'data' => [
                'connection_session_id' => 'mcs_456',
                'approval_url' => 'https://capell.test/marketplace/connect/mcs_456',
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
            ],
        ], 201),
    ]);

    // The banner's Set up account button mounts this action; the page header no longer lists it.
    Livewire::test(MarketplacePage::class)
        ->mountAction('connectMarketplaceAccount')
        ->assertRedirect('https://capell.test/marketplace/connect/mcs_456');
});

it('keeps extension managers in the workspace with safe recovery when the connection session cannot start', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    config([
        'app.url' => 'http://customer-site.test',
        'capell-marketplace.marketplace.base_url' => 'https://capell.test/api/v1',
        'capell-marketplace.marketplace.web_url' => 'https://capell.test',
    ]);

    Http::fake([
        'https://capell.test/api/v1/marketplace/connections' => Http::response([
            'message' => 'Marketplace unavailable.',
        ], 503),
    ]);

    Livewire::test(ExtensionsPage::class)
        ->mountAction('connectMarketplaceAccount')
        ->assertNoRedirect();

    $notification = FilamentNotificationSnapshots::pull()->sole();
    expect($notification->getTitle())->toBe(__('capell-marketplace::marketplace.marketplace.connection_failed'))
        ->and($notification->getBody())->toBe(__('capell-marketplace::marketplace.connection_failures.service'))
        ->and($notification->getActions())->toHaveCount(2);
});

it('does not allow view-only extensions users to mount connection actions', function (): void {
    grantInstalledExtensionsPageAccess();

    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    Livewire::test(ExtensionsPage::class)
        ->assertActionHidden('connectMarketplaceAccount')
        ->mountAction('connectMarketplaceAccount')
        ->assertSet('mountedActions', []);
});

it('hides marketplace connection details from view-only status cards', function (): void {
    MarketplaceInstance::query()->create([
        'instance_id' => '00000000-0000-4000-8000-000000000123',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'account_email' => 'ben@example.com',
        'last_heartbeat_at' => now(),
    ]);

    $content = view('capell-marketplace::filament.pages.extensions-page-marketplace-status', [
        'marketplaceConnection' => resolve(MarketplaceConnectionFormModel::class),
        'marketplaceConnectionActionsVisible' => false,
    ])->render();

    expect($content)
        ->toContain(__('capell-marketplace::marketplace.marketplace.status.connected.view_only_body'))
        ->not->toContain('ben@example.com')
        ->not->toContain('00000000-0000-4000-8000-000000000123');
});

it('renders safe commercial status when connection details are explicitly available', function (): void {
    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-commercial-status',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'connection_metadata' => [
            'commercial' => [
                'purchases' => [[
                    'name' => 'Publishing Studio',
                    'status' => 'active',
                    'access_ends_at' => '2027-07-16T00:00:00+00:00',
                    'protected_updates' => true,
                ]],
                'renewal_url' => 'https://capell.test/customer/packages',
                'support_url' => 'https://capell.test/support/request',
                'priority_support_price_cents' => 4900,
                'expired_explanation' => 'Installed software continues to run after expiry; protected updates and included support require renewal.',
            ],
        ],
        'last_heartbeat_at' => now(),
    ]);

    $content = view('capell-marketplace::filament.pages.extensions-page-marketplace-status', [
        'marketplaceConnection' => resolve(MarketplaceConnectionFormModel::class),
        'marketplaceConnectionActionsVisible' => true,
        'marketplaceConnectionDetailsVisible' => true,
    ])->render();

    expect($content)
        ->toContain(__('capell-marketplace::marketplace.purchases.page_title'))
        ->toContain('data-capell-marketplace-purchases-link')
        ->not->toContain('GBP 199.00')
        ->not->toContain('£49.00')
        ->not->toContain('https://capell.test/support/request')
        ->not->toContain('secret-value')
        ->not->toContain('acct_123');
});

it('opens the Extensions screen and says what to run when Marketplace was added but its tables are not there yet', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();
    Schema::drop('marketplace_install_attempt_events');
    Schema::drop('marketplace_install_attempts');

    Livewire::test(ExtensionsPage::class)
        ->assertOk()
        ->assertSee('php artisan capell:upgrade')
        ->assertActionHidden('marketplaceInstallOperations');
});

it('says nothing about an upgrade once the tables are there', function (): void {
    grantInstalledExtensionsPageManagementAccessForMarketplaceTest();

    Livewire::test(ExtensionsPage::class)->assertOk()->assertDontSee('Finish adding the Marketplace');
});
