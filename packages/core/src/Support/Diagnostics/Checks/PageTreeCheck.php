<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Models\Page;
use Illuminate\Support\Facades\Schema;

/**
 * Reports pages the tree puts somewhere other than under their own parent. A warning, because pages
 * still open at their addresses and nothing deletes or moves a page by its place in the tree.
 */
final class PageTreeCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.pages.tree';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = (string) __('capell-core::health.page_tree.label');

        if (! Schema::connection((new Page)->getConnectionName())->hasTable((new Page)->getTable())) {
            return new DoctorCheckResultData($label, true, (string) __('capell-core::health.page_tree.no_table'), severity: $this->severity());
        }

        $health = CheckPageTreeAction::run();

        return new DoctorCheckResultData(
            label: $label,
            passed: $health->isSound() && $health->hasSoundParents(),
            message: $health->summary(),
            remediation: $health->remedy(),
            severity: $this->severity(),
            evidence: ['pages' => $health->pages, 'misplaced' => $health->misplaced, 'without_a_usable_parent' => $health->brokenParentIds],
        );
    }
}
