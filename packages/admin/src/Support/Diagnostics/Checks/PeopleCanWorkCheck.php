<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics\Checks;

use Capell\Admin\Support\Users\PeopleWhoCannotWork;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Override;

/** Says when people with a role cannot open the pages of their site, and what the owner can do about it. */
final class PeopleCanWorkCheck implements DoctorCheck
{
    #[Override]
    public function check(bool $installSummary = false): DoctorCheckResultData
    {
        $people = PeopleWhoCannotWork::count();

        return new DoctorCheckResultData(
            label: __('capell-admin::message.people_can_work_label'),
            // The site itself runs, so this is a warning and never stops an install.
            passed: true,
            message: $people->message(),
            remediation: $people->remedy(),
            id: 'admin.people.can_work',
            severity: DoctorCheckSeverity::Warning,
            evidence: [
                'warning_count' => $people->total(),
                'no_site' => $people->withoutSite,
                'no_sign_in' => $people->withoutSignIn,
                'stopped_early' => $people->stoppedEarly,
                // A fact and no warning: an unexpected number is for the owner to notice.
                'every_site' => $people->everySite,
            ],
        );
    }
}
