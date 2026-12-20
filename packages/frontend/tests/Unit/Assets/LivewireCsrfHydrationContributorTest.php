<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\FrontendResourceKind;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Actions\CollectFrontendResourceContributionsAction;

function csrfHydrationResources(RenderingStrategyEnum $strategy): array
{
    $context = new FrontendResourceContextData(null, null, null, null, null, FrontendRuntimeManifestData::forRenderingStrategy($strategy));

    return collect(CollectFrontendResourceContributionsAction::run($context))
        ->map(fn (FrontendResourceContributionData $contribution) => $contribution->resource)
        ->filter(fn ($resource): bool => $resource->handle === 'capell-app/frontend:livewire-csrf-hydration')
        ->values()
        ->all();
}

it('adds the token hydration script to every page that runs Livewire', function (RenderingStrategyEnum $strategy): void {
    $resources = csrfHydrationResources($strategy);

    expect($resources)->toHaveCount(1)
        ->and($resources[0]->kind)->toBe(FrontendResourceKind::InlineScript)
        ->and((string) $resources[0]->source->content)->toContain('data-csrf-endpoint');
})->with([RenderingStrategyEnum::BladeWithIslands, RenderingStrategyEnum::FullLivewire]);

it('leaves pages without Livewire alone', function (): void {
    expect(csrfHydrationResources(RenderingStrategyEnum::BladeOnly))->toBe([]);
});

it('offers the script hash to hosts that build a hash-based CSP', function (): void {
    $content = (string) csrfHydrationResources(RenderingStrategyEnum::FullLivewire)[0]->source->content;

    expect(ResolveCspHashSourcesAction::run()->script)->toContain(CspHashSource::forContent($content));
});
