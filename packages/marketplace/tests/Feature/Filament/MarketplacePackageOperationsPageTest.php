<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Marketplace\Actions\RecordMarketplaceInstallAttemptEventAction;
use Capell\Marketplace\Enums\MarketplaceInstallAttemptEventLevel;
use Capell\Marketplace\Enums\MarketplaceInstallFailureStage;
use Capell\Marketplace\Enums\MarketplaceInstallFailureType;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceOperationType;
use Capell\Marketplace\Filament\Pages\MarketplacePackageOperationsPage;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Filament\Support\MarketplaceErrorPresenter;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Tests\Support\ClipboardScriptRunner;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    grantPackageOperationsPageAccess();
});

function grantPackageOperationsPageAccess(): void
{
    Permission::findOrCreate('View:ExtensionsPage', 'web');
    Permission::findOrCreate(ExtensionsPage::MANAGE_PERMISSION, 'web');

    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION);
}

function grantPackageOperationsPageViewOnly(): void
{
    Permission::findOrCreate('View:ExtensionsPage', 'web');
    Permission::findOrCreate(ExtensionsPage::MANAGE_PERMISSION, 'web');

    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
}

it('renders filterable package operations with selected operation details and timeline', function (): void {
    $attempt = marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Failed,
        'failure_reason' => 'Composer failed.',
        'failure_type' => MarketplaceInstallFailureType::ComposerConstraint->value,
        'failure_stage' => MarketplaceInstallFailureStage::Composer->value,
        'completed_at' => now(),
    ]);

    RecordMarketplaceInstallAttemptEventAction::run(
        attempt: $attempt,
        level: MarketplaceInstallAttemptEventLevel::Error,
        message: 'Composer failed',
        stage: MarketplaceInstallFailureStage::Composer,
    );

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'failed')
        ->set('selectedOperationId', $attempt->getKey())
        ->assertSee(__('capell-marketplace::marketplace.operations.page_title'))
        ->assertSee('SEO Suite')
        ->assertSee('composer_constraint')
        ->assertSee('Composer failed');
});

it('uses extension breadcrumbs and header actions with filament table search for package operations', function (): void {
    $seoAttempt = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/seo-suite',
        'extension_name' => 'SEO Suite',
        'status' => MarketplaceInstallIntentStatus::Failed,
        'completed_at' => now(),
    ]);

    $formsAttempt = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/forms',
        'extension_name' => 'Forms',
        'status' => MarketplaceInstallIntentStatus::Failed,
        'completed_at' => now(),
    ]);

    expect(resolve(MarketplacePackageOperationsPage::class)->getBreadcrumbs())->toBe([
        ExtensionsPage::getUrl() => __('capell-marketplace::marketplace.operations.extensions'),
        MarketplacePage::getUrl() => MarketplacePage::getNavigationLabel(),
        MarketplacePackageOperationsPage::getNavigationLabel(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->assertActionVisible('extensions')
        ->assertActionHasLabel('extensions', __('capell-marketplace::marketplace.operations.extensions'))
        ->assertActionHasUrl('extensions', ExtensionsPage::getUrl())
        ->assertActionVisible('marketplace')
        ->assertActionHasLabel('marketplace', MarketplacePage::getNavigationLabel())
        ->assertActionHasUrl('marketplace', MarketplacePage::getUrl())
        ->set('activeTab', 'failed')
        ->assertCanSeeTableRecords([$seoAttempt, $formsAttempt])
        ->searchTable('seo-suite')
        ->assertCanSeeTableRecords([$seoAttempt])
        ->assertCanNotSeeTableRecords([$formsAttempt])
        ->searchTable('forms')
        ->assertCanSeeTableRecords([$formsAttempt])
        ->assertCanNotSeeTableRecords([$seoAttempt]);
});

it('exposes redacted diagnostics and can mark operations resolved', function (): void {
    $attempt = marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Failed,
        'failure_reason' => 'Composer auth failed.',
        'failure_type' => MarketplaceInstallFailureType::ComposerAuth->value,
        'failure_stage' => MarketplaceInstallFailureStage::Composer->value,
        'diagnostic_context' => ['license_key' => 'lic_secret'],
        'completed_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'failed')
        ->set('selectedOperationId', $attempt->getKey())
        ->call('copyDiagnostics', $attempt->getKey())
        ->assertSet('diagnosticBundle', fn (?string $bundle): bool => is_string($bundle)
            && str_contains($bundle, 'composer_auth')
            && ! str_contains($bundle, 'lic_secret'))
        ->assertDispatched('marketplace-copy-diagnostics')
        ->call('markResolved', $attempt->getKey())
        ->assertSet('activeTab', 'resolved');

    expect($attempt->refresh()->resolved_at)->not->toBeNull();
});

it('copies the diagnostics on a plain-HTTP host, where the browser has no Clipboard API', function (): void {
    $page = ClipboardScriptRunner::element(Livewire::test(MarketplacePackageOperationsPage::class)->html(), '//*[@data-capell-marketplace-package-operations]');

    $outcome = ClipboardScriptRunner::run($page->getAttribute('x-on:marketplace-copy-diagnostics.window'), 'missing', [
        '$event' => ['detail' => ['diagnostics' => 'failure_type: composer_auth']],
    ]);

    expect($outcome['error'])->toBeNull()
        ->and($outcome['result'])->toBeTrue()
        ->and($outcome['execCommand'])->toBe([['command' => 'copy', 'value' => 'failure_type: composer_auth', 'selected' => true]]);
});

it('does not log raw operator exception details', function (): void {
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = ['message' => $entry->message, 'context' => $entry->context];
    });

    $notification = MarketplaceErrorPresenter::notification(
        'Marketplace failed',
        new RuntimeException('Bearer provider-secret'),
        ['extension_slug' => 'seo-suite'],
    );

    // The operator and the log both learn which action failed, never what the provider answered.
    expect($logged)->toHaveCount(1)
        ->and($logged[0]['context'])->toMatchArray([
            'extension_slug' => 'seo-suite',
            'exception_class' => RuntimeException::class,
        ])
        ->and(serialize($logged))->not->toContain('provider-secret')
        ->and(json_encode($notification->toArray(), JSON_THROW_ON_ERROR))->not->toContain('provider-secret');
});

it('registers marketplace navigation and resolves translated operation labels', function (): void {
    expect(MarketplacePage::shouldRegisterNavigation())->toBeTrue();

    foreach ([
        ...MarketplaceInstallIntentStatus::cases(),
        ...MarketplaceInstallFailureType::cases(),
        ...MarketplaceInstallFailureStage::cases(),
        ...MarketplaceInstallAttemptEventLevel::cases(),
    ] as $enum) {
        expect($enum->getLabel())
            ->not->toBe($enum->value)
            ->not->toStartWith('capell-marketplace::');
    }
});

it('shows auto-resolved successful attempts on the succeeded tab', function (): void {
    marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'completed_at' => now(),
        'resolved_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'succeeded')
        ->assertSee('SEO Suite')
        ->assertSee('capell-app/seo-suite');
});

it('does not mark active operations resolved through direct livewire calls', function (): void {
    $attempt = marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Running,
        'started_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->call('markResolved', $attempt->getKey());

    expect($attempt->refresh()->resolved_at)->toBeNull();
});

it('does not mutate package operations for extension viewers without manage permission', function (): void {
    grantPackageOperationsPageViewOnly();

    $failedAttempt = marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Failed,
        'failure_reason' => 'Composer failed.',
        'failure_type' => MarketplaceInstallFailureType::ComposerConstraint->value,
        'failure_stage' => MarketplaceInstallFailureStage::Composer->value,
        'completed_at' => now(),
        'resolved_at' => null,
    ]);
    $queuedAttempt = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/queued-suite',
        'extension_slug' => 'queued-suite',
        'status' => MarketplaceInstallIntentStatus::Queued,
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'failed')
        ->call('copyDiagnostics', $failedAttempt->getKey())
        ->assertSet('diagnosticBundle', null)
        ->call('retry', $failedAttempt->getKey())
        ->call('markResolved', $failedAttempt->getKey())
        ->call('cancel', $queuedAttempt->getKey());

    expect($failedAttempt->refresh()->resolved_at)->toBeNull()
        ->and(MarketplaceInstallAttempt::query()->where('retry_of_id', $failedAttempt->getKey())->exists())->toBeFalse()
        ->and($queuedAttempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::Queued);
});

it('lists every operation type together and can filter down to one of them', function (): void {
    $install = marketplacePackageOperationsPageAttempt([
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'operation' => MarketplaceOperationType::Install,
    ]);
    $update = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/redirects',
        'extension_slug' => 'redirects',
        'extension_name' => 'Redirects',
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'operation' => MarketplaceOperationType::Update,
    ]);
    $uninstall = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/forms',
        'extension_slug' => 'forms',
        'extension_name' => 'Forms',
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'operation' => MarketplaceOperationType::Uninstall,
        'uninstall_options' => ['delete_package' => true, 'delete_data' => false],
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'succeeded')
        ->assertCanSeeTableRecords([$install, $update, $uninstall])
        ->filterTable('operation', MarketplaceOperationType::Uninstall->value)
        ->assertCanSeeTableRecords([$uninstall])
        ->assertCanNotSeeTableRecords([$install, $update]);
});

it('does not show a completed attempt as the detail of an empty active tab', function (): void {
    marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Finished Suite',
        'composer_name' => 'capell-app/finished-suite',
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'completed_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->assertSet('activeTab', 'active')
        ->assertDontSee('Finished Suite')
        ->assertDontSee('capell-app/finished-suite')
        ->assertSee(__('capell-marketplace::marketplace.operations.detail_empty_tab', [
            'tab' => __('capell-marketplace::marketplace.operations.tab_active'),
        ]));
});

it('follows the visible tab when no operation has been chosen', function (): void {
    marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Running Suite',
        'composer_name' => 'capell-app/running-suite',
        'status' => MarketplaceInstallIntentStatus::Running,
        'started_at' => now(),
    ]);
    marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Finished Suite',
        'composer_name' => 'capell-app/finished-suite',
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'completed_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->assertSee('capell-app/running-suite')
        ->assertDontSee('capell-app/finished-suite')
        ->set('activeTab', 'succeeded')
        ->assertSee('capell-app/finished-suite')
        ->assertDontSee('capell-app/running-suite');
});

it('drops a chosen operation that does not belong to the tab the person switches to', function (): void {
    $failed = marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Broken Suite',
        'composer_name' => 'capell-app/broken-suite',
        'status' => MarketplaceInstallIntentStatus::Failed,
        'completed_at' => now(),
    ]);
    marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Finished Suite',
        'composer_name' => 'capell-app/finished-suite',
        'status' => MarketplaceInstallIntentStatus::Succeeded,
        'completed_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'failed')
        ->call('selectOperation', $failed->getKey())
        ->assertSee('capell-app/broken-suite')
        ->set('activeTab', 'succeeded')
        ->assertSet('selectedOperationId', null)
        ->assertSee('capell-app/finished-suite')
        ->assertDontSee('capell-app/broken-suite');
});

it('keeps a chosen operation when it belongs to the tab the person switches to', function (): void {
    $failed = marketplacePackageOperationsPageAttempt([
        'composer_name' => 'capell-app/broken-suite',
        'status' => MarketplaceInstallIntentStatus::Failed,
        'completed_at' => now(),
    ]);

    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('activeTab', 'failed')
        ->call('selectOperation', $failed->getKey())
        ->set('activeTab', 'all')
        ->assertSet('selectedOperationId', $failed->getKey())
        ->assertSee('capell-app/broken-suite');
});

it('explains a deep-linked attempt that lies outside the visible tab instead of presenting it as active', function (): void {
    $failed = marketplacePackageOperationsPageAttempt([
        'extension_name' => 'Broken Suite',
        'composer_name' => 'capell-app/broken-suite',
        'status' => MarketplaceInstallIntentStatus::Failed,
        'completed_at' => now(),
    ]);

    Livewire::withQueryParams(['tab' => 'active', 'operation' => $failed->getKey()])
        ->test(MarketplacePackageOperationsPage::class)
        ->assertSet('selectedOperationId', $failed->getKey())
        ->assertSee('capell-app/broken-suite')
        ->assertSee(__('capell-marketplace::marketplace.operations.detail_outside_tab', [
            'status' => MarketplaceInstallIntentStatus::Failed->getLabel(),
            'tab' => __('capell-marketplace::marketplace.operations.tab_active'),
        ]));

    Livewire::withQueryParams(['tab' => 'failed', 'operation' => $failed->getKey()])
        ->test(MarketplacePackageOperationsPage::class)
        ->assertSee('capell-app/broken-suite')
        ->assertDontSee(__('capell-marketplace::marketplace.operations.detail_outside_tab', [
            'status' => MarketplaceInstallIntentStatus::Failed->getLabel(),
            'tab' => __('capell-marketplace::marketplace.operations.tab_failed'),
        ]));
});

it('says so when a chosen operation no longer exists', function (): void {
    Livewire::test(MarketplacePackageOperationsPage::class)
        ->set('selectedOperationId', 987654)
        ->assertSee(__('capell-marketplace::marketplace.operations.detail_not_found'));
});

function marketplacePackageOperationsPageAttempt(array $overrides = []): MarketplaceInstallAttempt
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
