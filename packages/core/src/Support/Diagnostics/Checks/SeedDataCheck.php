<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Override;
use Throwable;

final class SeedDataCheck extends AbstractDoctorCheck
{
    #[Override]
    protected function id(): string
    {
        return 'core.seed-data.present';
    }

    #[Override]
    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    #[Override]
    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $issues = [];

        try {
            if (Site::query()->count() === 0) {
                $issues[] = (string) __('capell-core::doctor.seed_data.no_sites');
            }
        } catch (Throwable) {
            $issues[] = (string) __('capell-core::doctor.seed_data.sites_unreadable');
        }

        try {
            if (Language::query()->count() === 0) {
                $issues[] = (string) __('capell-core::doctor.seed_data.no_languages');
            }
        } catch (Throwable) {
            $issues[] = (string) __('capell-core::doctor.seed_data.languages_unreadable');
        }

        return $issues !== []
            ? new DoctorCheckResultData((string) __('capell-core::doctor.seed_data.label'), false, implode('; ', $issues) . '.', (string) __('capell-core::doctor.seed_data.remediation'))
            : new DoctorCheckResultData((string) __('capell-core::doctor.seed_data.label'), true, (string) __('capell-core::doctor.seed_data.passed'));
    }
}
