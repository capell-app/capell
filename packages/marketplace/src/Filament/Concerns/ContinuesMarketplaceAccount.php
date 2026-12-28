<?php

declare(strict_types=1);

namespace Capell\Marketplace\Filament\Concerns;

use Capell\Marketplace\Filament\Actions\MarketplaceConnectionFormModel;
use Livewire\Component;

/**
 * The step behind the button in a blocked-install notice, for every component that can bring such a notice up. Its view
 * listens for the event the button dispatches.
 *
 * It works for an account that is linked already, too: Capell asks for the email address to be verified before anybody
 * can approve the connection, and the way back records the verified address on this site.
 *
 * @mixin Component
 */
trait ContinuesMarketplaceAccount
{
    public function continueMarketplaceAccount(): void
    {
        $approvalUrl = resolve(MarketplaceConnectionFormModel::class)->startAccountConnection()->approvalUrl;

        if ($approvalUrl !== null) {
            $this->redirect($approvalUrl);
        }
    }
}
