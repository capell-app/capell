<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Filament\Resources\Users\Tables\UsersTable;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Users\PeopleWhoCannotWork;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\SiteAccess;
use Override;

/** Adds a "People" section to Site Health: whether everybody with a role can open the pages of their site. */
final readonly class PeopleSiteHealthReportExtender implements SiteHealthReportExtender
{
    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        // It counts people on every site and on none, so it is for somebody who looks after every site.
        if (InstallMode::isEmbedded() || ! SiteAccess::current()->isGlobal()) {
            return [];
        }

        $people = PeopleWhoCannotWork::count();

        return [new DiagnosticSectionData((string) __('capell-admin::message.people_can_work_section'), [new DiagnosticCheckData(
            status: $people->total() === 0 ? 'green' : 'amber',
            label: (string) __('capell-admin::message.people_can_work_label'),
            detail: $people->message(),
            remediation: $people->remedy(),
            fixUrl: $people->total() > 0 && UserResource::canViewAny() ? UserResource::getUrl('index', ['filters' => [UsersTable::CANNOT_WORK_FILTER => ['isActive' => true]]]) : null,
        )])];
    }
}
