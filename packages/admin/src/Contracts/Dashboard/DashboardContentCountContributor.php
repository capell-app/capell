<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Adds a tile to the dashboard's content status row, for example unread form messages.
 *
 * Tag the implementation with {@see self::TAG}. Return only counts this actor may see and only
 * a `url` they may open, scoped to the selected site when one is given. Return nothing when the
 * feature has no data to show for this actor. A contributor that throws is reported and left out.
 * It runs on every dashboard render, so keep it to a few indexed queries.
 *
 * @experimental
 */
interface DashboardContentCountContributor
{
    public const string TAG = 'capell.admin.dashboard-content-counts';

    /** @return list<DashboardContentCountData> */
    public function counts(Authenticatable $actor, ?int $siteId): array;
}
