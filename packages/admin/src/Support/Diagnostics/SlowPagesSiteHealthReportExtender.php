<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Actions\SlowPages\DescribeSlowPageAction;
use Capell\Admin\Contracts\Diagnostics\SiteAwareSiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Override;

/** Adds one line about slow pages to Site Health while there are any. The page itself lists them. */
final readonly class SlowPagesSiteHealthReportExtender implements SiteAwareSiteHealthReportExtender
{
    public function __construct(private ListSlowPagesAction $slowPages) {}

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        return $this->sectionsForSite(null);
    }

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sectionsForSite(?int $siteId): array
    {
        $slowest = $this->slowPages->forSite($siteId, 1)[0] ?? null;

        // Pages slow only once come last. Every page is slow once after an update, which is no reason for a warning.
        if (! $slowest instanceof SlowPageData || $slowest->times < 2) {
            return [];
        }

        $count = $this->slowPages->countForSite($siteId);

        return [new DiagnosticSectionData((string) __('capell-admin::slow_pages.heading'), [new DiagnosticCheckData(
            status: 'amber',
            label: (string) __('capell-admin::slow_pages.heading'),
            detail: trans_choice('capell-admin::slow_pages.found', $count, [
                'count' => $count,
                'page' => DescribeSlowPageAction::run($slowest)->title,
                'seconds' => SlowPageData::seconds($slowest->usualMilliseconds),
            ]),
            remediation: (string) __('capell-admin::slow_pages.found_remediation'),
            fixUrl: '#slow-pages',
            fixLabel: (string) __('capell-admin::slow_pages.show'),
        )])];
    }
}
