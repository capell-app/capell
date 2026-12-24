<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics\Checks;

use Capell\Admin\Support\Permissions\HostAccountPolicies;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Override;

/** Says what happens to a host's own Users and Roles screens while it has no policy for them. */
final class HostAccountPolicyCheck implements DoctorCheck
{
    #[Override]
    public function check(bool $installSummary = false): DoctorCheckResultData
    {
        $notice = HostAccountPolicies::notice();

        return new DoctorCheckResultData(
            label: __('capell-admin::message.host_accounts_label'),
            // A failed check of an application's own stops the install, and this one never should.
            passed: true,
            message: $notice ?? __('capell-admin::message.host_accounts_ok'),
            id: 'admin.host_accounts.policy',
            severity: DoctorCheckSeverity::Warning,
            evidence: ['warning_count' => $notice === null ? 0 : 1],
        );
    }
}
