<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Adds headline figures to the dashboard's KPI row: the last 30 days against the 30 before.
 * Return nothing the actor may not see. Authority is checked on every dashboard view;
 * cache raw measurements, not authorised figures.
 *
 * @experimental
 */
interface DashboardKpiContributor
{
    public const string TAG = 'capell.admin.dashboard-kpis';

    /** @return list<DashboardKpiData> */
    public function kpis(Authenticatable $actor, ?int $siteId): array;
}
