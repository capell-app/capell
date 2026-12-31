<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Actions\FindPageUrlsMissingSiteDomainsAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\Schema;

final class PageUrlSiteDomainsCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.page-urls.site-domains';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        if (! Schema::hasTable(TableName::resolve('page_urls')) || ! Schema::hasTable(TableName::resolve('site_domains')) || ! Schema::hasTable(TableName::resolve('sites')) || ! Schema::hasTable(TableName::resolve('languages'))) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.page_urls.label'), true, (string) __('capell-core::doctor.page_urls.skipped'));
        }

        $missing = FindPageUrlsMissingSiteDomainsAction::run();

        if ($missing->isEmpty()) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.page_urls.label'), true, (string) __('capell-core::doctor.page_urls.passed'));
        }

        $examples = $missing->take(5)->map(fn (PageUrl $pageUrl): string => sprintf('#%d site:%d language:%d', $pageUrl->getKey(), $pageUrl->site_id, $pageUrl->language_id))->implode(', ');

        return new DoctorCheckResultData(
            (string) __('capell-core::doctor.page_urls.label'),
            false,
            (string) __('capell-core::doctor.page_urls.missing', ['count' => $missing->count(), 'examples' => $examples]),
            (string) __('capell-core::doctor.page_urls.remediation'),
        );
    }
}
