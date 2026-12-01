<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Frontend\Providers\FrontendServiceProvider;

/**
 * Adds the stale snapshot reload script (LivewireStaleSnapshotReloadScript) to pages that run Livewire.
 */
final readonly class LivewireStaleSnapshotReloadContributor implements FrontendResourceContributor
{
    public function __construct(private LivewireStaleSnapshotReloadScript $script) {}

    public function resources(FrontendResourceContextData $context): array
    {
        if (! $context->runtime->usesLivewire) {
            return [];
        }

        return [new FrontendResourceContributionData(FrontendResourceData::inlineScript(
            handle: 'capell-app/frontend:livewire-stale-snapshot-reload',
            package: FrontendServiceProvider::$packageName,
            content: $this->script->content($context->language?->code),
        ))];
    }
}
