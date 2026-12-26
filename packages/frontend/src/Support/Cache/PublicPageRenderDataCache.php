<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Concerns\HasCache;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PublicRead\PublicReadStampData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Core\ThemeStudio\Preview\ThemePreviewContext;
use Capell\Frontend\Contracts\CapturesRenderedModelIdentities;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\FrontendResourceSelectionPolicy;
use Capell\Frontend\Contracts\PublicContentWidgetPayloadBuilder;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\CachedPublicPageRenderData;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use Capell\Frontend\Data\RenderedModelIdentitiesData;
use Capell\Frontend\Enums\CacheEnum;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Support\Loader\ListedPages;
use Capell\Frontend\Support\Loader\PageCachePolicy;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;
use ReflectionParameter;

final class PublicPageRenderDataCache
{
    use HasCache;

    /** How long visits wait for another one that is building the same page before one of them builds it too. */
    private const int BUILD_WAIT_SECONDS = 5;

    /**
     * @var array<string, array<int, string>>
     */
    private array $cacheKeysByIdentity = [];

    public function __construct(
        private readonly PublicRenderDataContributorRegistry $contributors,
        private readonly PublicRenderDataCacheDependencyRegistry $dependencies,
        private readonly RenderedModelChangeLog $changes,
        private readonly RetrievedModelRecorder $recorder,
    ) {}

    /**
     * @param  Closure(): PublicPageRenderData  $builder
     */
    public function remember(FrontendRenderContextData $context, Closure $builder): PublicPageRenderData
    {
        // Previews can include unpublished content and must never read or populate public entries.
        if (app()->bound(FrontendContextReader::class)
            && resolve(FrontendContextReader::class)->renderPayload()->renderAudience === FrontendRenderAudience::Preview) {
            return $builder();
        }

        $metadata = $this->contributors->metadata($context);
        $key = $this->keyForContext($context, $metadata);

        if ($key === null || config('capell-frontend.public_render_data_cache') !== true) {
            return $builder();
        }

        // Without the number this request opened with, nothing could tell a later change from an
        // earlier one, so nothing is stored. The same goes for a page that could not be noted
        // against a record it depends on, because others keep that record busy.
        $openedAt = $this->changes->openedAt();

        if ($openedAt === null || ! $this->dependencies->registerAll($metadata->cacheDependencies, $key)) {
            return $builder();
        }

        $this->rememberKeyForIdentity($context, $key);

        $tracker = resolve(RenderedModelTracker::class);
        $capturing = $tracker instanceof CapturesRenderedModelIdentities ? $tracker : null;
        $built = false;

        // The records stay free while the page is built. A change made meanwhile takes a higher
        // number than this request opened with, so what is stored here is not used after it.
        /** @var CachedPublicPageRenderData $entry */
        $entry = resolve(CapellCacheManager::class)->rememberCache(
            $key,
            function () use ($context, $builder, $capturing, $openedAt, $metadata, &$built): CachedPublicPageRenderData {
                $built = true;

                return $this->build($context, $builder, $capturing, $openedAt, $metadata->cacheDependencies);
            },
            accepts: fn (mixed $entry): bool => $this->isCurrent($entry, $capturing),
            waitSeconds: self::BUILD_WAIT_SECONDS,
        );

        // A hit retrieves none of the models the render showed: declare them again so
        // caches that record which pages show a model still see this one.
        if (! $built && $capturing instanceof CapturesRenderedModelIdentities && $entry->modelIdentities instanceof RenderedModelIdentitiesData) {
            $capturing->trackIdentities($entry->modelIdentities);
        }

        return $entry->renderData;
    }

    public function invalidate(string $pageType, int $pageId, int $siteId, int $languageId): void
    {
        $identity = $this->identity($pageType, $pageId, $siteId, $languageId);

        foreach ($this->cacheKeysByIdentity[$identity] ?? [] as $key) {
            $this->removeCacheKey($key);
        }

        unset($this->cacheKeysByIdentity[$identity]);

        $this->incrementCacheKey(CacheEnum::publicRenderDataGeneration($pageType, $pageId, $siteId, $languageId));
    }

    public function keyForContext(FrontendRenderContextData $context, ?PublicRenderDataContributionMetadataData $metadata = null): ?string
    {
        $page = $context->page;

        if (! $page instanceof Model || ! $page instanceof Pageable) {
            return null;
        }

        if (! $context->site instanceof Site || ! $context->language instanceof Language || ! $context->runtimeManifest instanceof FrontendRuntimeManifestData) {
            return null;
        }

        // A page type that is never cached renders for one visitor: its render data
        // (content widget payloads included) must not reach the shared store.
        if (PageCachePolicy::neverCached($page)) {
            return null;
        }

        // A payload can hold a list of pages, which on this page follows the visitor's own access.
        if (resolve(ListedPages::class)->areMadeForVisitor()) {
            return null;
        }

        // Rules that cannot be read leave nothing safe to store or reuse.
        if (! resolve(PublicReadEligibilityState::class)->stamp() instanceof PublicReadStampData) {
            return null;
        }

        return CacheEnum::publicRenderData(
            pageType: $page::class,
            pageId: (int) $page->getKey(),
            siteId: (int) $context->site->getKey(),
            languageId: (int) $context->language->getKey(),
            renderingStrategy: $context->runtimeManifest->renderingStrategy->value,
            contentVersion: $this->contentVersion($context, $metadata) . '-gen-' . $this->currentGeneration(
                $page::class,
                (int) $page->getKey(),
                (int) $context->site->getKey(),
                (int) $context->language->getKey(),
            ),
        );
    }

    /**
     * An entry is used only while every record it shows is as it was when its
     * request opened. One that cannot name its models would hide them from the
     * tracker on every hit, so it is built again while capturing them.
     */
    private function isCurrent(mixed $entry, ?CapturesRenderedModelIdentities $capturing): bool
    {
        return $entry instanceof CachedPublicPageRenderData
            && (! $capturing instanceof CapturesRenderedModelIdentities || $entry->modelIdentities instanceof RenderedModelIdentitiesData)
            && ($entry->changesAt === null || now()->getTimestamp() < $entry->changesAt)
            && ! $this->changes->changedSince($entry->shownRecords, $entry->openedAt);
    }

    /**
     * @param  Closure(): PublicPageRenderData  $builder
     * @param  list<PublicRenderDataCacheDependencyData>  $dependencies
     */
    private function build(FrontendRenderContextData $context, Closure $builder, ?CapturesRenderedModelIdentities $capturing, int $openedAt, array $dependencies): CachedPublicPageRenderData
    {
        $renderData = null;
        $this->changes->noteDeclaredRecords();
        $this->recorder->start();
        $capturing?->startCapturingIdentities();

        try {
            $renderData = $builder();
        } finally {
            $identities = $capturing?->stopCapturingIdentities();

            if ($renderData instanceof PublicPageRenderData) {
                // Loaded by the request before the render was built.
                $this->recorder->include($context->page, $context->site, $context->language, $context->layout, $context->theme);
            }

            if ($identities instanceof RenderedModelIdentitiesData) {
                $this->recorder->includeIdentities($identities);
            }

            // A package can name a record it depends on without loading it.
            $this->recorder->add(array_values(array_filter(array_map(
                static fn (PublicRenderDataCacheDependencyData $dependency): ?string => RenderedModelChangeLog::identityOfMorph($dependency->modelType, $dependency->modelId),
                $dependencies,
            ), is_string(...))), null);

            $recording = $this->recorder->stop();
        }

        $this->changes->markShown($recording['identities']);

        return new CachedPublicPageRenderData($renderData, $identities, $recording['identities'], $openedAt, $recording['changesAt']);
    }

    /**
     * The stored shape of an entry: the constructor property names and types of
     * PublicPageRenderData and of the entry around it. Entries written before
     * either class changed are never read back.
     */
    private function renderDataShape(): string
    {
        $parameters = [
            ...new ReflectionMethod(PublicPageRenderData::class, '__construct')->getParameters(),
            ...new ReflectionMethod(CachedPublicPageRenderData::class, '__construct')->getParameters(),
        ];

        return hash('xxh128', implode('|', array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName() . ':' . $parameter->getType(),
            $parameters,
        )));
    }

    private function contentVersion(FrontendRenderContextData $context, ?PublicRenderDataContributionMetadataData $metadata = null): string
    {
        $values = [
            $this->renderDataShape(),
            $context->page instanceof Model ? $context->page->updated_at?->getTimestamp() : null,
            $this->translationTimestamp($context->page instanceof Model ? $context->page : null),
            $context->layout?->updated_at?->getTimestamp(),
            $this->translationTimestamp($context->layout),
            $context->theme?->updated_at?->getTimestamp(),
            $this->translationTimestamp($context->theme),
            $context->site?->updated_at?->getTimestamp(),
            $this->translationTimestamp($context->site),
            $this->payloadBuilderFingerprint(),
            $this->themePreviewFingerprint(),
            $this->resourceSelectionFingerprint(),
            ($metadata ?? $this->contributors->metadata($context))->fingerprint,
            $this->publicReadEligibilityStamp(),
            $this->requestOrigin(),
        ];

        return hash('xxh128', implode('|', array_map(
            fn (mixed $value): string => (string) ($value ?? '0'),
            $values,
        )));
    }

    /**
     * Render data embeds links and references to other pages, which drop out
     * when a page stops being publicly readable. Restriction rules can change
     * without any page being saved (an access policy edit, a scheduled
     * opening), so the eligibility stamp (revision and next scheduled
     * transition) is part of the identity.
     */
    private function publicReadEligibilityStamp(): string
    {
        return resolve(PublicReadEligibilityState::class)->stamp()?->key() ?? 'unreadable';
    }

    /**
     * Resource plans store absolute asset URLs built from the request root, so two domains
     * (or schemes) serving one site must not share an entry. Invalidation is unaffected: it
     * bumps the generation inside the content version, which retires every origin's entry.
     */
    private function requestOrigin(): string
    {
        return request()->getSchemeAndHttpHost();
    }

    private function resourceSelectionFingerprint(): string
    {
        $policies = [];
        foreach (app()->tagged(FrontendResourceSelectionPolicy::TAG) as $policy) {
            if ($policy instanceof FrontendResourceSelectionPolicy) {
                $policies[] = $policy::class;
            }
        }

        return hash('sha256', json_encode($policies, JSON_THROW_ON_ERROR));
    }

    private function payloadBuilderFingerprint(): string
    {
        if (! app()->bound(PublicContentWidgetPayloadBuilder::class)) {
            return 'no-content-widget-payload-builder';
        }

        return resolve(PublicContentWidgetPayloadBuilder::class)->fingerprint();
    }

    private function themePreviewFingerprint(): string
    {
        $preview = resolve(ThemePreviewContext::class);

        if (! $preview->previewing) {
            return 'no-theme-preview';
        }

        return sprintf(
            'theme-preview:%s:%s',
            $preview->themeKey ?? '',
            $preview->presetKey ?? '',
        );
    }

    private function translationTimestamp(?Model $model): ?int
    {
        $translation = $model?->relationLoaded('translation') === true
            ? $model->getRelation('translation')
            : null;
        $updatedAt = $translation instanceof Model ? $translation->getAttribute('updated_at') : null;

        return $updatedAt instanceof CarbonInterface ? $updatedAt->getTimestamp() : null;
    }

    private function rememberKeyForIdentity(FrontendRenderContextData $context, string $key): void
    {
        $page = $context->page;

        if (! $page instanceof Model || ! $page instanceof Pageable || ! $context->site instanceof Site || ! $context->language instanceof Language) {
            return;
        }

        $identity = $this->identity($page::class, (int) $page->getKey(), (int) $context->site->getKey(), (int) $context->language->getKey());
        $this->cacheKeysByIdentity[$identity] ??= [];

        if (! in_array($key, $this->cacheKeysByIdentity[$identity], true)) {
            $this->cacheKeysByIdentity[$identity][] = $key;
        }
    }

    private function identity(string $pageType, int $pageId, int $siteId, int $languageId): string
    {
        return sprintf('%s:%d:%d:%d', $pageType, $pageId, $siteId, $languageId);
    }

    private function currentGeneration(string $pageType, int $pageId, int $siteId, int $languageId): int
    {
        $generation = $this->getFromCache(CacheEnum::publicRenderDataGeneration($pageType, $pageId, $siteId, $languageId));

        return is_int($generation) ? $generation : 0;
    }
}
