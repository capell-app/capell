<?php

declare(strict_types=1);

use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Support\Dashboard\Alerts\HealthDashboardAlertContributor;
use Capell\Marketplace\Actions\CheckSiteLicenceAction;
use Capell\Marketplace\Enums\SiteLicenceState;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

/** Asserts a dashboard card carries the given state, whatever the attribute line breaks. */
function licenceDashboardCard(string $kind, string $key, string $attribute, string $value, bool $present = true): Closure
{
    return static function (Testable $component) use ($kind, $key, $attribute, $value, $present): void {
        $pattern = sprintf('/data-%s-card="%s"\s+data-%s="%s"/', $kind, $key, $attribute, $value);
        expect((bool) preg_match($pattern, (string) $component->html()))->toBe($present);
    };
}

function actingAsUpgradeViewer(): void
{
    Permission::findOrCreate('View:UpgradePage', 'web');
    test()->actingAs(test()->createUserWithPermission('View:UpgradePage'));
}

function storeLicenceAnswer(SiteLicenceState $state): void
{
    Cache::forever(CheckSiteLicenceAction::CACHE_KEY, ['state' => $state->value, 'unlicensed_packages' => [], 'sites_used' => null, 'site_limit' => null, 'checked_at' => now()->toIso8601String()]);
    Cache::flexible(HealthDashboardAlertContributor::checksCacheKey(null), [300, 3600], static fn (): array => ['failing' => 0, 'warnings' => 0, 'critical' => 0, 'total' => 1]);
}

it('turns the Updates and security card red when the licence has expired', function (): void {
    actingAsUpgradeViewer();
    storeLicenceAnswer(SiteLicenceState::Expired);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(licenceDashboardCard('status', 'updates', 'state', 'critical'))
        ->assertSee(SiteLicenceState::Expired->noticeHeading());
});

it('keeps the card out of the red for an active licence or a staging site', function (SiteLicenceState $state): void {
    actingAsUpgradeViewer();
    storeLicenceAnswer($state);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertDontSee(SiteLicenceState::Expired->noticeHeading())
        ->tap(licenceDashboardCard('status', 'updates', 'state', 'critical', present: false));
})->with([SiteLicenceState::Licensed, SiteLicenceState::NonProduction]);

it('keeps unchecked updates visible alongside the licence status', function (SiteLicenceState $licenceState, string $cardState): void {
    actingAsUpgradeViewer();
    storeLicenceAnswer($licenceState);

    $card = Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(licenceDashboardCard('status', 'updates', 'state', $cardState))
        ->assertSee(__('capell-admin::dashboard.alerts.updates.not_checked'))
        ->assertDontSee(__('capell-admin::dashboard.alerts.updates.healthy'));

    if ($licenceState === SiteLicenceState::Expired) {
        $card->assertSee(SiteLicenceState::Expired->noticeHeading());
    }
})->with([
    'active licence' => [SiteLicenceState::Licensed, 'unavailable'],
    'expired licence' => [SiteLicenceState::Expired, 'critical'],
]);
