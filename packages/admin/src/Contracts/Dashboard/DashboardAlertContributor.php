<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Adds status cards, or signals on an existing card (same key), to the dashboard's status strip.
 * Core cards: `health`, `updates`, `content`. Return nothing the actor may not see; keep it cheap,
 * since it runs on every dashboard view (the strip is cached for a minute per actor and site).
 *
 * @experimental
 */
interface DashboardAlertContributor
{
    public const string TAG = 'capell.admin.dashboard-alerts';

    /** @return list<DashboardAlertData> */
    public function alerts(Authenticatable $actor, ?int $siteId): array;
}
