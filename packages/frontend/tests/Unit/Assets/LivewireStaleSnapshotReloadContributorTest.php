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
use Capell\Frontend\Actions\ResolveFrontendResourcePlanAction;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;

function staleSnapshotReloadContext(RenderingStrategyEnum $strategy): FrontendResourceContextData
{
    return new FrontendResourceContextData(null, null, null, null, null, FrontendRuntimeManifestData::forRenderingStrategy($strategy));
}

function staleSnapshotReloadResources(RenderingStrategyEnum $strategy): array
{
    return collect(CollectFrontendResourceContributionsAction::run(staleSnapshotReloadContext($strategy)))
        ->map(fn (FrontendResourceContributionData $contribution) => $contribution->resource)
        ->filter(fn ($resource): bool => $resource->handle === 'capell-app/frontend:livewire-stale-snapshot-reload')
        ->values()
        ->all();
}

it('adds the stale snapshot reload script to every page that runs Livewire', function (): void {
    $resources = staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands);

    expect($resources)->toHaveCount(1)
        ->and($resources[0]->kind)->toBe(FrontendResourceKind::InlineScript)
        ->and((string) $resources[0]->source->content)->toContain('livewire.interceptRequest')->toContain('status !== 404');
});

it('leaves pages without Livewire alone', function (): void {
    expect(staleSnapshotReloadResources(RenderingStrategyEnum::BladeOnly))->toBe([]);
});

it('offers the emitted script hash to hosts that build a hash-based CSP', function (): void {
    $context = staleSnapshotReloadContext(RenderingStrategyEnum::BladeWithIslands);
    $plan = ResolveFrontendResourcePlanAction::run(CollectFrontendResourceContributionsAction::run($context));
    $rendered = resolve(FrontendResourcePlanRenderer::class)->render($plan, $context);
    $hash = CspHashSource::forContent((string) staleSnapshotReloadResources(RenderingStrategyEnum::BladeWithIslands)[0]->source->content);

    expect($rendered->scriptHashSources)->toContain($hash)
        ->and(ResolveCspHashSourcesAction::run()->script)->toContain($hash);
});
