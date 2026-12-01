<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Frontend\Providers\FrontendServiceProvider;
use RuntimeException;

/**
 * Offers a reload when a Livewire update from a page rendered by an earlier release is refused
 * with a 404, instead of Livewire's error modal (see resources/js/livewire-stale-snapshot-reload.js).
 */
final class LivewireStaleSnapshotReloadContributor implements FrontendResourceContributor
{
    public function resources(FrontendResourceContextData $context): array
    {
        if (! $context->runtime->usesLivewire) {
            return [];
        }

        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/livewire-stale-snapshot-reload.js');

        throw_unless(is_string($source) && str_contains($source, 'interceptRequest'), RuntimeException::class, 'The Livewire stale snapshot reload script is missing from the Frontend package.');

        return [new FrontendResourceContributionData(FrontendResourceData::inlineScript(
            handle: 'capell-app/frontend:livewire-stale-snapshot-reload',
            package: FrontendServiceProvider::$packageName,
            content: $source,
        ))];
    }
}
