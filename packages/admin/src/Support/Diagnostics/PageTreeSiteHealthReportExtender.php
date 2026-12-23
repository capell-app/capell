<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Override;

/** Adds a "Page tree" section to Site Health: whether every page is under its own parent. */
final readonly class PageTreeSiteHealthReportExtender implements SiteHealthReportExtender
{
    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        $health = CheckPageTreeAction::run();
        $remedy = $health->remedy();

        return [new DiagnosticSectionData((string) __('capell-core::health.page_tree.section'), [new DiagnosticCheckData(
            status: $remedy === null ? 'green' : 'amber',
            label: (string) __('capell-core::health.page_tree.label'),
            detail: $health->summary(),
            remediation: $remedy,
        )])];
    }
}
