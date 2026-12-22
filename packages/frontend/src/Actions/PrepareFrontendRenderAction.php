<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PreparedFrontendRenderData;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class PrepareFrontendRenderAction
{
    use AsFake;
    use AsObject;

    public function handle(
        FrontendContextReader $context,
        FrontendRenderContextData $renderContext,
    ): PreparedFrontendRenderData {
        $renderContext->theme?->loadMissing('blueprint');

        $runtimeResolution = ResolveFrontendRuntimeAction::run($context);
        $renderer = resolve(FrontendResponseRendererRegistry::class)
            ->forRuntime($runtimeResolution->runtime);

        $renderContext->runtimeManifest = $runtimeResolution->runtimeManifest;
        $renderContext->publicRenderData = resolve(PublicPageRenderDataCache::class)
            ->remember($renderContext, fn (): PublicPageRenderData => BuildPublicPageRenderDataAction::run($renderContext));

        Event::dispatch(new FrontendRenderPreparing($context, $renderContext));
        resolve(ThemeViewRegistrar::class)->refresh();

        $context->setFrontendData('runtimeManifest', $runtimeResolution->runtimeManifest);
        $context->setFrontendData('publicPageRenderData', $renderContext->publicRenderData);
        $context->setFrontendData('resourcePlan', $renderContext->publicRenderData->resourcePlan);
        $context->setFrontendData('mediaHints', $renderContext->publicRenderData->mediaHints);
        $context->setFrontendData(
            'lcpMediaUrl',
            $renderContext->publicRenderData->mediaHints[0]->mediaUrl
                ?? $renderContext->publicRenderData->mediaHints[0]->url
                ?? null,
        );
        // Asked before rendering, where a package may still query for its answer.
        if ($renderContext->page instanceof Pageable) {
            resolve(PublicPageTextRegistry::class)->isHidden($renderContext->page);
        }

        $context->setFrontendData('breadcrumbAncestors', $this->breadcrumbAncestors($renderContext));
        $context->setFrontendData(
            'performanceReport',
            BuildPublicRenderPerformanceReportAction::run($renderContext->publicRenderData, $renderContext),
        );

        return new PreparedFrontendRenderData(
            runtime: $runtimeResolution->runtime,
            runtimeManifest: $runtimeResolution->runtimeManifest,
            renderer: $renderer,
            renderContext: $renderContext,
        );
    }

    /**
     * Load the served page's ancestors now, so the head's default BreadcrumbList needs no query while rendering.
     *
     * @return list<array{name: string, url: ?string}>
     */
    private function breadcrumbAncestors(FrontendRenderContextData $renderContext): array
    {
        if ($renderContext->isError || ! $renderContext->page instanceof Pageable || ! $renderContext->site instanceof Site || ! $renderContext->language instanceof Language) {
            return [];
        }

        $trail = [];
        foreach (PageLoader::getPageAncestors($renderContext->page, $renderContext->language, $renderContext->site) ?? [] as $ancestor) {
            $pageUrl = $ancestor->relationLoaded('pageUrl') ? $ancestor->getRelation('pageUrl') : null;
            $url = $pageUrl instanceof Model ? $pageUrl->getAttribute('full_url') : null;
            $trail[] = ['name' => BuildPublicHeadDataAction::trailName($ancestor), 'url' => is_string($url) ? $url : null];
        }

        return $trail;
    }
}
