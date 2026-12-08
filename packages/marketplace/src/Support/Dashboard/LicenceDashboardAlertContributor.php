<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Marketplace\Actions\CheckSiteLicenceAction;
use Capell\Marketplace\Enums\SiteLicenceState;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/**
 * Adds the site licence to the dashboard's Updates and security card, from the last stored
 * licence answer (no network call). Sites with no paid packages have no answer and add nothing.
 */
final class LicenceDashboardAlertContributor implements DashboardAlertContributor
{
    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        if (! $actor instanceof Authorizable || ! CapellAbility::allowsFor($actor, 'View:UpgradePage')) {
            return [];
        }

        $status = CheckSiteLicenceAction::make()->current();
        if ($status === null || $status->state === SiteLicenceState::NonProduction) {
            return [];
        }

        $signal = $status->state->showsNotice()
            ? new DashboardAlertSignalData('licence', $status->state->noticeHeading(), 1, $status->state === SiteLicenceState::Expired ? DashboardAlertStateEnum::Critical : DashboardAlertStateEnum::Attention)
            : new DashboardAlertSignalData('licence', (string) __('capell-marketplace::licence.dashboard.active'), 0, DashboardAlertStateEnum::Healthy);

        return [new DashboardAlertData(
            key: 'updates',
            title: (string) __('capell-admin::dashboard.alerts.updates.title'),
            healthyMessage: (string) __('capell-admin::dashboard.alerts.updates.healthy'),
            signals: [$signal],
            sort: 20,
        )];
    }
}
