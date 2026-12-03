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
use Illuminate\Contracts\Routing\UrlGenerator;
use RuntimeException;

final class ActivityBeaconResourceContributor implements FrontendResourceContributor
{
    private const string ENDPOINT_PLACEHOLDER = "'/_capell/activity'";

    private const string COUNTER_PLACEHOLDER = 'const firstPartyCounter = false';

    public function __construct(
        private readonly ActivitySettingsReader $settings,
        private readonly FrontendContextReader $frontendContext,
        private readonly UrlGenerator $url,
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

        $endpoint = json_encode($this->url->to('/_capell/activity'), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/activity-beacon.js');

        throw_if(
            ! is_string($source) || substr_count($source, self::ENDPOINT_PLACEHOLDER) !== 1 || substr_count($source, self::COUNTER_PLACEHOLDER) !== 1,
            RuntimeException::class,
            'The Capell activity beacon script is missing from the Frontend package.',
        );

        $script = strtr($source, [
            self::ENDPOINT_PLACEHOLDER => $endpoint,
            self::COUNTER_PLACEHOLDER => 'const firstPartyCounter = ' . ($this->consentSettings->firstPartyCounterEnabled() ? 'true' : 'false'),
        ]);

        return [new FrontendResourceContributionData(FrontendResourceData::inlineScript(
            handle: 'capell-app/frontend:activity-beacon',
            package: FrontendServiceProvider::$packageName,
            content: $script,
        ))];
    }
}
