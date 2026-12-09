<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Reports;

use Capell\Admin\Facades\CapellAdmin;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class NormalizeReportVisibilitySettingsAction
{
    use AsFake;
    use AsObject;

    /**
     * Turns the report-by-role matrix back into the stored role => report => enabled map.
     *
     * @param  array<int|string, mixed>  $reportVisibility  one row per report, role boxes keyed by role position
     * @param  list<string>  $roleNames  role names in the same order the matrix columns were built
     * @return array<string, array<string, bool>>
     */
    public function handle(array $reportVisibility, array $roleNames): array
    {
        $registeredReportKeys = array_fill_keys(array_keys(CapellAdmin::getReports()), true);
        $settings = [];

        foreach ($reportVisibility as $reportState) {
            if (! is_array($reportState)) {
                continue;
            }

            $reportKey = is_string($reportState['report_key'] ?? null) ? $reportState['report_key'] : '';
            if ($reportKey === '') {
                continue;
            }

            if (! isset($registeredReportKeys[$reportKey])) {
                continue;
            }

            $roles = is_array($reportState['roles'] ?? null) ? $reportState['roles'] : [];

            foreach ($roleNames as $index => $roleName) {
                if ($roleName === '') {
                    continue;
                }

                $settings[$roleName][$reportKey] = (bool) ($roles[$index] ?? false);
            }
        }

        return $settings;
    }
}
