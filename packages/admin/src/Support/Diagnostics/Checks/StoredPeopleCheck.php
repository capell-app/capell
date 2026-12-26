<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics\Checks;

use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\StoredPeopleColumns;
use Override;

/** Says when Capell or an extension has records about people that the next upgrade still has to bring back. */
final class StoredPeopleCheck implements DoctorCheck
{
    #[Override]
    public function check(bool $installSummary = false): DoctorCheckResultData
    {
        $left = StoredPeopleColumns::leftUnderEarlierName();

        return new DoctorCheckResultData(
            label: __('capell-admin::message.stored_people_check_label'),
            passed: true,
            message: $left === [] ? __('capell-admin::message.stored_people_check_ok') : __('capell-admin::message.stored_people_check_found', [
                'columns' => implode(', ', array_map(static fn (string $column, int $rows): string => sprintf('%s (%d)', $column, $rows), array_keys($left), $left)),
                'name' => HostUserType::EARLIER_NAME,
            ]),
            id: 'admin.stored_people.earlier_name',
            severity: DoctorCheckSeverity::Warning,
            evidence: ['warning_count' => $left === [] ? 0 : 1],
        );
    }
}
