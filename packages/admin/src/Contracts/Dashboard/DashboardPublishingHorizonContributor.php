<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardPublicationItemData;
use Illuminate\Contracts\Auth\Authenticatable;

/** Upcoming publishing sources that support the dashboard's requested planning horizon. @experimental */
interface DashboardPublishingHorizonContributor extends DashboardPublishingContributor
{
    /** @return list<DashboardPublicationItemData> */
    public function buildForHorizon(Authenticatable $actor, ?int $siteId, ?string $language, int $horizonDays): array;
}
