<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Dashboard\Alerts;

use Capell\Admin\Actions\Dashboard\BuildWorkFirstPublishingAction;
use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Data\Dashboard\DashboardPublicationItemData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/**
 * Content card: drafts waiting for review (when a review workflow is installed), and pages scheduled
 * to publish in the next seven days, flagging any that cannot publish as they stand.
 * SEO Suite can add broken links by returning the `content` key.
 */
final readonly class ContentDashboardAlertContributor implements DashboardAlertContributor
{
    public function __construct(private DashboardApprovalsDataProvider $approvals) {}

    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        $signals = [];
        $approvals = $this->approvals->build($actor, $siteId, 1);
        if ($approvals->available && $approvals->canReview) {
            $waiting = $approvals->assignedReviewCount + $approvals->teamReviewCount;
            $signals[] = new DashboardAlertSignalData(
                key: 'awaiting-review',
                label: trans_choice('capell-admin::dashboard.alerts.content.awaiting_review', $waiting, ['count' => $waiting]),
                count: $waiting,
                state: $waiting > 0 ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
            );
        }

        $scheduled = BuildWorkFirstPublishingAction::run($actor, $siteId, null);
        $blocked = count(array_filter($scheduled, static fn (DashboardPublicationItemData $item): bool => $item->readiness === 'blocked'));
        $signals[] = new DashboardAlertSignalData(
            key: 'scheduled-blocked',
            label: trans_choice('capell-admin::dashboard.alerts.content.scheduled_blocked', $blocked, ['count' => $blocked]),
            count: $blocked,
            state: $blocked > 0 ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
        );

        return [new DashboardAlertData(
            key: 'content',
            title: (string) __('capell-admin::dashboard.alerts.content.title'),
            healthyMessage: trans_choice('capell-admin::dashboard.alerts.content.healthy', count($scheduled), ['count' => count($scheduled)]),
            signals: $signals,
            sort: 30,
        )];
    }
}
