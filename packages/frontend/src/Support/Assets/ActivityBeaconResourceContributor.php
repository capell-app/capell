<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Models\Page;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Providers\FrontendServiceProvider;

final class ActivityBeaconResourceContributor implements FrontendResourceContributor
{
    public function __construct(
        private readonly ActivitySettingsReader $settings,
        private readonly FrontendContextReader $frontendContext,
        private readonly ActivityBeaconScript $script,
        private readonly ConsentSettings $consentSettings,
    ) {}

    public function resources(FrontendResourceContextData $context): array
    {
        $request = request();

        // The page is cached and served to every visitor, so nothing here may depend on who
        // rendered it: a static page artifact is built from the console and a crawler can be
        // the first visitor of a cached page. The beacon endpoint refuses crawlers itself.
        if (! $this->settings->collectionEnabled()
            || $this->frontendContext->isError()
            || ! $context->page instanceof Page
            || ! $context->page->shouldLogVisit()
            || $request->query('signature') !== null
            || $request->query('__theme_preview') !== null
        ) {
            return [];
        }

        return [new FrontendResourceContributionData(FrontendResourceData::inlineScript(
            handle: 'capell-app/frontend:activity-beacon',
            package: FrontendServiceProvider::$packageName,
            content: $this->script->content($this->consentSettings->firstPartyCounterEnabled()),
        ))];
    }
}
