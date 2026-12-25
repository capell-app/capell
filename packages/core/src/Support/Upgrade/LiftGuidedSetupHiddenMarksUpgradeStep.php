<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Actions\FirstRun\LiftGuidedSetupHiddenMarksAction;
use Capell\Core\Actions\FirstRun\NameGuidedSetupTitlesAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Lets search engines find the pages an earlier "Set up your site" made, also where the person publishes
 * each one by hand and never uses its Publish site, and gives such a site its own name in the browser tab.
 * Safe to run again.
 */
final class LiftGuidedSetupHiddenMarksUpgradeStep extends AbstractUpgradeStep
{
    public function id(): string
    {
        return 'core.lift-guided-setup-hidden-marks';
    }

    public function label(): string
    {
        return 'Let search engines find the pages guided setup made, and name the site in the browser tab';
    }

    #[Override]
    public function shouldRun(UpgradeContext $context): bool
    {
        return $this->sites()->exists();
    }

    public function run(UpgradeContext $context): bool
    {
        foreach ($this->sites()->lazyById() as $site) {
            LiftGuidedSetupHiddenMarksAction::run($site);
            NameGuidedSetupTitlesAction::run($site);
        }

        return true;
    }

    /** Neither the mark nor the installer's title was a person's choice; there is nothing to put back. */
    #[Override]
    public function rollback(UpgradeContext $context): bool
    {
        return true;
    }

    /** @return Builder<Site> */
    private function sites(): Builder
    {
        return Site::query()->whereNotNull('meta->guided_setup->page_uuids');
    }
}
