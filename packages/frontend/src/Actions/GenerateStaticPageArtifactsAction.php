<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\PublishPublicArtefactAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\SiteAccessContextData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\FrontendRenderPayload;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Data\StaticPageArtifactSourceData;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Loader\PageCachePolicy;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\Static\StaticPageArtifactPathResolver;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class GenerateStaticPageArtifactsAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly Kernel $kernel,
        private readonly StaticPageArtifactStore $store,
        private readonly StaticPageArtifactPathResolver $pathResolver,
    ) {}

    /**
     * @param  array<int, string>  $urls
     * @return array<string, mixed>
     */
    public function handle(?int $siteId = null, array $urls = []): array
    {
        $refreshLivewireVersion = ! $this->store->hasCurrentLivewireVersion();
        if ($siteId !== null || $urls !== []) {
            $this->store->assertCurrentLivewireVersion();
        }

        $artifacts = [];
        $failures = [];
        $withheld = [];

        $matchedUrls = $this->pageUrls($siteId, $urls, function (PageUrl $pageUrl) use (&$artifacts, &$failures, &$withheld): void {
            $siteDomain = $this->siteDomainFor($pageUrl);

            if (! $siteDomain instanceof SiteDomain) {
                return;
            }

            // A page type that is never cached renders per-visitor output (an application page,
            // whichever middleware answers first, such as a sign-in redirect). The export is a
            // cache every visitor is served, so the page is withheld without rendering it, and
            // any copy exported before its type changed is withdrawn.
            if (PageCachePolicy::neverCached($pageUrl->pageable)) {
                $this->withdraw($pageUrl, $siteDomain);
                $withheld[] = $pageUrl->url;

                return;
            }

            $this->clearRenderData();
            // The rules this page is rendered under; checked again when it is written.
            $builtUnder = resolve(PublicReadEligibilityState::class)->freshStamp($pageUrl->site_id);

            $request = $this->requestFor($pageUrl, $siteDomain);

            try {
                $response = $this->render($request, $pageUrl, $siteDomain);
            } catch (Throwable $throwable) {
                $failures[] = $pageUrl->url . ': ' . $throwable->getMessage();

                return;
            }

            // A response its route marked private, or a successful no-store page, is per-user
            // output served only by Laravel: withdraw any earlier copy so the web server cannot
            // serve it to every visitor. A marked redirect is withheld rather than failing the
            // export. A no-store redirect on its own (visitor language detection sends one) says
            // nothing about the page, so it stays a failure below and keeps the existing files.
            if (PrivateFrontendResponse::isMarked($request)
                || ($response->isSuccessful() && PrivateFrontendResponse::isMarked($request, $response))) {
                $this->withdraw($pageUrl, $siteDomain);
                $withheld[] = $pageUrl->url;

                return;
            }

            if (! $response->isSuccessful()) {
                $failures[] = __('capell-frontend::messages.static_page_response_failed', [
                    'url' => $pageUrl->url,
                    'status' => $response->getStatusCode(),
                ]);

                return;
            }

            $reader = resolve(FrontendContextReader::class);
            $renderData = $reader->renderPayload()->publicPageRenderData;
            $source = StaticPageArtifactSourceData::fromModels($reader->page(), $reader->site(), $reader->language(), $reader->layout(), $reader->theme());

            // Output that is unsafe to publish (a baked CSRF token, a render-contract breach)
            // is served only by Laravel too, so an earlier copy must not outlive it.
            if (! $this->isWritableHtmlResponse($response)) {
                $this->withdraw($pageUrl, $siteDomain);
                $withheld[] = $pageUrl->url;

                return;
            }

            if (! $renderData instanceof PublicPageRenderData) {
                $renderContext = $this->renderContextFor($pageUrl);

                if (! $renderContext instanceof FrontendRenderContextData) {
                    return;
                }

                $renderData = BuildPublicPageRenderDataAction::run($renderContext);
                $source = StaticPageArtifactSourceData::fromModels(
                    $renderContext->page,
                    $renderContext->site,
                    $renderContext->language,
                    $renderContext->layout,
                    $renderContext->theme,
                );
            }

            $file = $this->pathResolver->pathForPageUrl($pageUrl, $siteDomain);
            $written = false;
            resolve(PublicRenderDataCacheDependencyRegistry::class)->writeStaticArtifact(
                $renderData->extensionCacheDependencies,
                $file,
                $renderData->extensionSurrogateKeys,
                function () use ($file, $response, $pageUrl, $builtUnder, &$written): void {
                    // A page behind time-bounded or since-changed rules is not
                    // exported: it is served only by Laravel, which checks it.
                    $written = PublishPublicArtefactAction::run(
                        $this->store,
                        $pageUrl->site_id,
                        $builtUnder,
                        [$pageUrl],
                        function (PublicArtefactPermit $permit) use ($file, $response, $pageUrl): bool {
                            $this->store->putOwnedHtml($permit, $file, (string) $response->getContent(), $pageUrl->site_id);

                            return true;
                        },
                    );
                },
            );

            if (! $written) {
                $withheld[] = $pageUrl->url;

                return;
            }

            $artifacts[] = BuildStaticPageArtifactMetadataAction::run($pageUrl, $renderData, $source, $response, $file)->toArray();
        });

        foreach (array_diff(array_values(array_unique($urls)), $matchedUrls) as $url) {
            $failures[] = __('capell-frontend::messages.static_page_url_unmatched', ['url' => $url]);
        }

        // A completed manifest is the receipt for the whole requested export.
        // Keep the last receipt when any required page could not be rendered.
        throw_if($failures !== [], RuntimeException::class, __('capell-frontend::messages.static_generation_incomplete', [
            'failures' => implode("\n", $failures),
        ]));

        $manifest = [
            'generated_at' => Date::now()->toIso8601String(),
            'livewire_version' => $this->store->livewireVersion(),
            'artifacts' => $artifacts,
            // Pages served only by Laravel: private responses, and pages the current public-read rules keep from export.
            'withheld' => $withheld,
        ];

        $this->store->exclusive(function () use ($manifest, $artifacts, $refreshLivewireVersion): void {
            // A filtered receipt cannot account for orphaned files from earlier
            // exports. Only a complete successful rebuild can certify the tree.
            if ($refreshLivewireVersion) {
                $this->store->forgetObsoleteHtml(array_column($artifacts, 'file'));
            }

            $this->store->writeManifest($manifest);
        });

        return $manifest;
    }

    /**
     * @param  array<int, string>  $urls
     * @return list<string>
     */
    private function pageUrls(?int $siteId, array $urls, callable $callback): array
    {
        $matchedUrls = [];

        PageUrl::query()
            ->with(['language', 'site.theme', 'pageable.blueprint', 'pageable.layout', 'pageable.site.theme'])
            ->enabled()
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId))
            ->when($urls !== [], fn (Builder $query): Builder => $query->whereIn('url', $urls))
            ->where('url', 'not like', '%*%')
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('type')
                    ->orWhere('type', '!=', UrlTypeEnum::Redirect);
            })
            ->whereHasMorph('pageable', '*', fn (Builder $query): Builder => $query->publishedDate())
            ->orderBy('id')
            ->orderBy('site_id')
            ->orderBy('language_id')
            ->orderBy('url')
            ->lazyById()
            ->each(function (PageUrl $pageUrl) use ($callback, &$matchedUrls): void {
                if ($pageUrl->pageable instanceof Pageable) {
                    $matchedUrls[] = $pageUrl->url;
                    $callback($pageUrl);
                }
            });

        return array_values(array_unique($matchedUrls));
    }

    private function siteDomainFor(PageUrl $pageUrl): ?SiteDomain
    {
        return $pageUrl->siteDomain()
            ->enabled()
            ->orderByDesc('default')
            ->orderBy('id')
            ->first();
    }

    private function requestFor(PageUrl $pageUrl, SiteDomain $siteDomain): Request
    {
        return Request::create(rtrim($siteDomain->full_url, '/') . $pageUrl->url, \Symfony\Component\HttpFoundation\Request::METHOD_GET);
    }

    private function withdraw(PageUrl $pageUrl, SiteDomain $siteDomain): void
    {
        $file = $this->pathResolver->pathForPageUrl($pageUrl, $siteDomain);

        $this->store->exclusive(function () use ($file): void {
            $this->store->forgetHtml($file);
        });
    }

    private function render(Request $request, PageUrl $pageUrl, SiteDomain $siteDomain): Response
    {
        $policy = resolve(SiteAccessPolicyRegistry::class)->resolve(new SiteAccessContextData(
            request: $request,
            site: $pageUrl->site,
            siteDomain: $siteDomain,
        ));

        throw_if(
            $policy?->active === true,
            RuntimeException::class,
            sprintf('Static generation is prohibited for protected site host [%s].', $siteDomain->domain),
        );

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    private function clearRenderData(): void
    {
        $context = resolve(FrontendContextReader::class);
        $context->setFrontendData('publicPageRenderData', null);
        $context->setFrontendData('runtimeManifest', null);
        $context->setFrontendData('resourcePlan', null);
        $context->setFrontendData('renderedFrontendResources', null);
        $context->setFrontendData('mediaHints', null);
        $context->setFrontendData('lcpMediaUrl', null);
        $context->setFrontendData('publicHtmlSafetyInspected', null);
        $context->setFrontendData('publicHtmlSafetyInspectedHash', null);
    }

    private function isWritableHtmlResponse(Response $response): bool
    {
        $contentType = (string) $response->headers->get('content-type', 'text/html');

        if (! str_contains($contentType, 'text/html')) {
            return false;
        }

        $content = $response->getContent();

        if (is_string($content) && resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($content)) {
            return false;
        }

        if (is_string($content)) {
            $payload = resolve(FrontendContextReader::class)->renderPayload();

            if ($payload->publicHtmlSafetyInspected
                && $payload->publicHtmlSafetyInspectedHash === hash('xxh128', $content)) {
                return true;
            }
        }

        if (! is_string($content)) {
            return true;
        }

        try {
            AssertPublicRenderContractAction::run($response);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private function renderContextFor(PageUrl $pageUrl): ?FrontendRenderContextData
    {
        $page = $pageUrl->pageable;

        if (! $page instanceof Pageable) {
            return null;
        }

        $site = $pageUrl->site;
        $language = $pageUrl->language;
        $layout = $page instanceof Page ? $page->layout : null;
        $theme = $site?->theme;

        $context = new FrontendRenderContextData(
            page: $page,
            site: $site,
            language: $language,
            layout: $layout,
            theme: $theme,
        );
        $contextReader = $this->contextReaderFor($page, $site, $language, $layout, $theme);
        $context->runtimeManifest = ResolveFrontendRuntimeAction::run($contextReader)->runtimeManifest;

        return $context;
    }

    private function contextReaderFor(
        Pageable $page,
        ?Site $site,
        ?Language $language,
        ?Layout $layout,
        ?Theme $theme,
    ): FrontendContextReader {
        return new class($page, $site, $language, $layout, $theme) implements FrontendContextReader
        {
            /**
             * @var array<string, mixed>
             */
            private array $data = [];

            public function __construct(
                private readonly Pageable $page,
                private readonly ?Site $site,
                private readonly ?Language $language,
                private readonly ?Layout $layout,
                private readonly ?Theme $theme,
            ) {}

            public function site(): ?Site
            {
                return $this->site;
            }

            public function language(): ?Language
            {
                return $this->language;
            }

            public function page(): Pageable
            {
                return $this->page;
            }

            public function layout(): ?Layout
            {
                return $this->layout;
            }

            public function theme(): ?Theme
            {
                return $this->theme;
            }

            public function params(): array
            {
                return [];
            }

            public function slug(): ?string
            {
                return null;
            }

            public function isError(): bool
            {
                return false;
            }

            public function setFrontendData(string $key, mixed $value): self
            {
                $this->data[$key] = $value;

                return $this;
            }

            public function getFrontendData(?string $key = null): mixed
            {
                if ($key === null) {
                    return $this->data;
                }

                return $this->data[$key] ?? null;
            }

            public function renderPayload(): FrontendRenderPayload
            {
                return FrontendRenderPayload::fromBag($this->data);
            }
        };
    }
}
