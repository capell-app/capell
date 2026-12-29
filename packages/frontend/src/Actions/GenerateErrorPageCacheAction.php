<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\PublishPublicArtefactAction;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Enums\ErrorPageStatusEnum;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageLanguage;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Support\Error\ErrorPagePathResolver;
use Capell\Frontend\Support\Error\ErrorPageRegenerationScope;
use Capell\Frontend\Support\State\FrontendState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Date;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @method static array<int, array<string, mixed>> run(Site $site, bool $recordIsReady = false)
 */
final class GenerateErrorPageCacheAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly ThemePreviewRendererInterface $renderer,
        private readonly ErrorPagePathResolver $pathResolver,
        private readonly ErrorPageManifestStore $manifestStore,
        private readonly ErrorPageFallbackManifestStore $fallbackManifestStore,
    ) {}

    /**
     * @param  bool  $recordIsReady  Whether the site's error page was just made, and is only to be drawn.
     * @return array<int, array<string, mixed>>
     */
    public function handle(Site $site, bool $recordIsReady = false): array
    {
        return resolve(FrontendState::class)->preserving(fn (): array => $this->generate($site, $recordIsReady));
    }

    /** @return array<int, array<string, mixed>> */
    private function generate(Site $site, bool $recordIsReady): array
    {
        throw_unless(app()->bound(StaticErrorPageStore::class), RuntimeException::class, 'No static error page store is registered.');

        $store = resolve(StaticErrorPageStore::class);
        $site->loadMissing(['language', 'siteDomains.language', 'theme', 'translations', 'logo']);

        $page = ($recordIsReady ? resolve(PageCreator::class)->findErrorPage($site) : null) ?? resolve(ErrorPageRegenerationScope::class)->whileGenerating(
            (int) $site->getKey(),
            fn (): Page => resolve(PageCreator::class)->createErrorPage($site, $site->getAllLanguages()),
        );
        $entries = [];
        $fallbackEntries = [];

        // The rules these pages are rendered under; checked again as each is written.
        $builtUnder = resolve(PublicReadEligibilityState::class)->freshStamp((int) $site->getKey());

        $site->siteDomains->each(function (SiteDomain $siteDomain) use ($page, $site, $store, $builtUnder, &$entries, &$fallbackEntries): void {
            $language = $siteDomain->language ?? $site->language;

            if (! $language instanceof Language) {
                return;
            }

            $statusCopy = $this->statusCopy($page, $language);
            $logoUrl = $this->underOriginOf($siteDomain, fn (): string => $this->logoUrl($site));

            foreach (ErrorPageStatusEnum::cases() as $status) {
                $copyForStatus = $statusCopy[(int) $status->value] ?? null;

                $html = $this->underOriginOf($siteDomain, fn (): string => $this->renderHtml($site, $page, $siteDomain, $language, $copyForStatus));
                $path = $this->pathResolver->pathForDomainAndStatus($siteDomain, $status->value);

                // Served without Laravel: written only if the public-read rules
                // it was rendered under still hold (else Laravel renders it).
                if (! PublishPublicArtefactAction::run($store, $site->id, $builtUnder, [], static function (PublicArtefactPermit $permit) use ($store, $path, $html): bool {
                    $store->put($permit, $path, $html);

                    return true;
                })) {
                    continue;
                }

                $entries[] = [
                    'scheme' => $siteDomain->getAttributes()['scheme'] ?? null,
                    'port' => $siteDomain->port,
                    'domain' => $siteDomain->domain,
                    'path' => $siteDomain->path ?? '/',
                    'site_id' => $site->id,
                    'site_domain_id' => $siteDomain->id,
                    'language_id' => $language->id,
                    'status' => $status->value,
                    'file' => $path,
                    'generated_at' => Date::now()->toIso8601String(),
                ];
            }

            $fallbackEntries[] = [
                'scheme' => $siteDomain->getAttributes()['scheme'] ?? null,
                'port' => $siteDomain->port,
                'domain' => $siteDomain->domain,
                'path' => $siteDomain->path ?? '/',
                'site_domain_id' => $siteDomain->id,
                'locale' => ErrorPageLanguage::localeOf($language),
                'logo_url' => $logoUrl,
                'copy' => $statusCopy,
            ];
        });

        $this->manifestStore->replaceSite($site->id, $entries);
        $this->fallbackManifestStore->replaceSite($site->id, $fallbackEntries);

        return $entries;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function statusCopy(Page $page, Language $language): array
    {
        $pageTranslation = $page->translations()->where('language_id', $language->id)->first();

        if (! $pageTranslation instanceof Translation) {
            return [];
        }

        $copy = $pageTranslation->meta['error_status_copy'] ?? [];

        if (! is_array($copy)) {
            return [];
        }

        $normalized = [];

        foreach ($copy as $status => $entry) {
            if (is_array($entry)) {
                $normalized[(int) $status] = [
                    'headline' => (string) ($entry['headline'] ?? ''),
                    'description' => (string) ($entry['description'] ?? ''),
                ];
            }
        }

        return $normalized;
    }

    /**
     * Regeneration runs inside whatever request changed the site (usually an administrator's),
     * and these artefacts are served to the public on the domain they were built for. Build
     * them as a request to that domain so asset and root URLs carry its origin, not the
     * administrator's, then put the triggering request back.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function underOriginOf(SiteDomain $siteDomain, Closure $callback): mixed
    {
        $previous = request();
        $urls = resolve(UrlGenerator::class);
        $domainRequest = Request::create($siteDomain->root_url . '/');

        app()->instance('request', $domainRequest);
        $urls->setRequest($domainRequest);

        try {
            return $callback();
        } finally {
            app()->instance('request', $previous);
            $urls->setRequest($previous);
        }
    }

    private function logoUrl(Site $site): string
    {
        $url = $site->logo?->getUrl();

        return is_string($url) && $url !== '' ? $url : asset('capell-logo.svg');
    }

    /**
     * @param  array<string, string>|null  $copyForStatus
     */
    private function renderHtml(Site $site, Page $page, SiteDomain $siteDomain, Language $language, ?array $copyForStatus): string
    {
        $siteTranslation = $site->translations->first(
            fn (Translation $translation): bool => $translation->language_id === $language->id,
        ) ?? $site->translation;

        $pageTranslation = $page->translations()->where('language_id', $language->id)->first();

        $renderSite = $site->fresh(['language', 'siteDomains.language', 'theme', 'logo']);
        $renderPage = $page->fresh(['layout', 'site', 'translations', 'blueprint']);

        if ($siteTranslation instanceof Translation) {
            $renderSite?->setRelation('translation', $siteTranslation);
        }

        if ($pageTranslation instanceof Translation) {
            $statusTranslation = $this->applyStatusCopy($pageTranslation, $copyForStatus);
            $renderPage?->setRelation('translation', $statusTranslation);
        }

        if (! $renderSite instanceof Site || ! $renderPage instanceof Page) {
            return '';
        }

        $renderSiteDomain = $renderSite->siteDomains->firstWhere('id', $siteDomain->id) ?? $siteDomain;
        $renderSite->setRelation('siteDomain', $renderSiteDomain);

        // The preview renderer restores this context before static validation.
        resolve(FrontendState::class)->reset()
            ->withSite($renderSite)->withPage($renderPage)
            ->withLayout($renderPage->layout)->withTheme($renderSite->theme)
            ->withLanguage($language)->withDomain($renderSiteDomain)
            ->setFrontendData('renderAudience', FrontendRenderAudience::Public);

        $content = $this->renderer->render($renderSite->theme, $renderSite, $renderPage, $language, $renderSiteDomain)->getContent();
        $html = is_string($content) ? $content : '';

        AssertPublicRenderContractAction::run(new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html']));

        return $html;
    }

    /**
     * Clone the translation in-memory and override title/content with the
     * per-status copy. Never persisted — render-only.
     *
     * @param  array<string, string>|null  $copyForStatus
     */
    private function applyStatusCopy(Translation $pageTranslation, ?array $copyForStatus): Translation
    {
        $statusTranslation = $pageTranslation->replicate();
        $statusTranslation->setRelations($pageTranslation->getRelations());

        if ($copyForStatus !== null) {
            $statusTranslation->title = $copyForStatus['headline'] ?? $pageTranslation->title;
            $statusTranslation->content = '<p>' . ($copyForStatus['description'] ?? '') . '</p>';
            $meta = $statusTranslation->meta;

            // The formatted heading belongs to the title of the page, not to the headline of another status.
            if (is_array($meta) && PageHeading::differs($meta[PageHeading::TITLE_KEY] ?? null, $statusTranslation->title)) {
                unset($meta[PageHeading::TITLE_KEY]);
                $statusTranslation->meta = $meta;
            }
        }

        return $statusTranslation;
    }
}
