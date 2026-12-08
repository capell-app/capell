<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Dashboard\Alerts;

use Capell\Admin\Actions\Upgrade\ReadLatestUpgradeSnapshotAction;
use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/**
 * Updates and security card, from the last update check: package updates and security advisories.
 * Other packages add signals to it (Marketplace adds the licence) by returning the `updates` key.
 */
final class UpdatesDashboardAlertContributor implements DashboardAlertContributor
{
    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        if (! $actor instanceof Authorizable || ! CapellAbility::allowsFor($actor, 'View:UpgradePage')) {
            return [];
        }

        $snapshot = ReadLatestUpgradeSnapshotAction::run();
        $signals = [];
        if ($snapshot === null) {
            $signals[] = new DashboardAlertSignalData(
                key: 'update-check',
                label: (string) __('capell-admin::dashboard.alerts.updates.not_checked'),
                count: 0,
                state: DashboardAlertStateEnum::Unavailable,
            );
        } else {
            $updates = count($snapshot->updates);
            $security = array_values(array_filter($snapshot->advisories, static fn (array $notice): bool => ($notice['type'] ?? null) === 'security'));
            $severe = array_filter($security, static fn (array $notice): bool => in_array($notice['severity'] ?? null, ['critical', 'high'], true));

            $signals[] = new DashboardAlertSignalData(
                key: 'security-advisories',
                label: trans_choice('capell-admin::dashboard.alerts.updates.advisories', count($security), ['count' => count($security)]),
                count: count($security),
                state: match (true) {
                    $severe !== [] => DashboardAlertStateEnum::Critical,
                    $security !== [] => DashboardAlertStateEnum::Attention,
                    default => DashboardAlertStateEnum::Healthy,
                },
            );
            $signals[] = new DashboardAlertSignalData(
                key: 'package-updates',
                label: trans_choice('capell-admin::dashboard.alerts.updates.updates', $updates, ['count' => $updates]),
                count: $updates,
                state: $updates > 0 ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
            );
        }

        return [new DashboardAlertData(
            key: 'updates',
            title: (string) __('capell-admin::dashboard.alerts.updates.title'),
            healthyMessage: (string) __('capell-admin::dashboard.alerts.updates.healthy'),
            signals: $signals,
            sort: 20,
            url: UpgradePage::getUrl(),
            emptyMessage: (string) __('capell-admin::dashboard.alerts.updates.not_checked'),
        )];
    }
}
