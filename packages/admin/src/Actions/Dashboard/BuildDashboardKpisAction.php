<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardKpiContributor;
use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** Collects every KPI contribution in order; a contributor that throws is logged and skipped. */
final class BuildDashboardKpisAction
{
    use AsFake;
    use AsObject;

    /** @return list<DashboardKpiData> */
    public function handle(Authenticatable $actor, ?int $siteId): array
    {
        // Contributors must check current authority, including role and team changes.
        return $this->build($actor, $siteId);
    }

    /** @return list<DashboardKpiData> */
    public function build(Authenticatable $actor, ?int $siteId): array
    {
        $kpis = [];
        foreach (app()->tagged(DashboardKpiContributor::TAG) as $contributor) {
            if (! $contributor instanceof DashboardKpiContributor) {
                continue;
            }

            try {
                foreach ($contributor->kpis($actor, $siteId) as $kpi) {
                    if ($kpi instanceof DashboardKpiData) {
                        $kpis[$kpi->key] = $kpi;
                    }
                }
            } catch (Throwable $throwable) {
                Log::warning('A dashboard KPI contributor failed and was skipped.', ['contributor' => $contributor::class, 'exception' => $throwable::class]);
            }
        }

        $kpis = array_values($kpis);
        usort($kpis, static fn (DashboardKpiData $left, DashboardKpiData $right): int => [$left->sort, $left->key] <=> [$right->sort, $right->key]);

        return $kpis;
    }
}
