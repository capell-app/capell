<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Models\Layout;
use Capell\Core\Support\TableName;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Schema;

final class DefaultThemeAndLayoutCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.defaults.theme-layout';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $issues = [];

        if (Schema::hasTable(TableName::resolve('themes')) && ! resolve(ConnectionResolverInterface::class)->table(TableName::resolve('themes'))->where('default', true)->exists()) {
            $issues[] = (string) __('capell-core::doctor.default_records.no_theme');
        }

        if (Schema::hasTable(TableName::resolve('layouts')) && ! Layout::query()->default()->exists()) {
            $issues[] = (string) __('capell-core::doctor.default_records.no_layout');
        }

        return $issues !== []
            ? new DoctorCheckResultData((string) __('capell-core::doctor.default_records.label'), false, implode('; ', $issues) . '.', (string) __('capell-core::doctor.default_records.remediation'))
            : new DoctorCheckResultData((string) __('capell-core::doctor.default_records.label'), true, (string) __('capell-core::doctor.default_records.passed'));
    }
}
