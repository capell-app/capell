<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics\Checks;

use Capell\Admin\Support\Permissions\RowsUnderEarlierUserName;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Override;

/** Says when an application has rows about its people that it no longer finds under their present name. */
final class EarlierUserNameCheck implements DoctorCheck
{
    #[Override]
    public function check(bool $installSummary = false): DoctorCheckResultData
    {
        $notice = RowsUnderEarlierUserName::notice();

        return new DoctorCheckResultData(
            label: __('capell-admin::message.earlier_user_name_label'),
            // They are the application's own rows, so this never stops an install.
            passed: true,
            message: $notice ?? __('capell-admin::message.earlier_user_name_ok'),
            id: 'admin.host_accounts.earlier_name',
            severity: DoctorCheckSeverity::Warning,
            evidence: ['warning_count' => $notice === null ? 0 : 1],
        );
    }
}
