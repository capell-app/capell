<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Core\Actions\Health\RunHealthCheckAction;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Support\Health\HealthCheckRegistry;
use Illuminate\Support\Str;
use Override;

/** Adds the checks `capell:health` runs, such as free disk space, to Site Health. */
final readonly class RegisteredChecksSiteHealthReportExtender implements SiteHealthReportExtender
{
    /** Site Health already lists these under "Server checks". */
    private const array LISTED_ELSEWHERE = ['core.package-cache'];

    public function __construct(private HealthCheckRegistry $registry, private RunHealthCheckAction $runner) {}

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        $checks = [];

        foreach ($this->registry->checks() as $check) {
            if (! in_array($check->id(), self::LISTED_ELSEWHERE, true)) {
                $checks[] = $this->check($this->runner->handle($check->id()));
            }
        }

        return $checks === [] ? [] : [new DiagnosticSectionData((string) __('capell-admin::diagnostics.registered_checks'), $checks)];
    }

    private function check(HealthCheckResultData $result): DiagnosticCheckData
    {
        return new DiagnosticCheckData(
            status: match ($result->status) {
                HealthStatus::Healthy => 'green',
                HealthStatus::Warning => 'amber',
                default => 'red',
            },
            label: Str::ucfirst(str_replace(['-', '_', '.'], ' ', Str::after($result->id, '.'))),
            detail: $result->summary,
            remediation: $result->remediation,
        );
    }
}
