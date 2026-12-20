<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Frontend\Providers\FrontendServiceProvider;

/**
 * Adds the CSRF hydration script (LivewireCsrfHydrationScript) to pages that run Livewire, which
 * are served with an empty token so the shared HTML cache can store them.
 */
final readonly class LivewireCsrfHydrationContributor implements FrontendResourceContributor
{
    public function __construct(private LivewireCsrfHydrationScript $script) {}

    public function resources(FrontendResourceContextData $context): array
    {
        if (! $context->runtime->usesLivewire) {
            return [];
        }

        return [new FrontendResourceContributionData(FrontendResourceData::inlineScript(
            handle: 'capell-app/frontend:livewire-csrf-hydration',
            package: FrontendServiceProvider::$packageName,
            content: $this->script->content(),
        ))];
    }
}
