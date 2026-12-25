<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Themes;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Themes\PreviewsPageLikeRecords;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\ThemeStudio\Exceptions\ThemeViewNotFoundException;
use Capell\Frontend\Actions\PrepareFrontendRenderAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Override;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

final class FrontendThemePreviewRenderer implements PreviewsPageLikeRecords, ThemePreviewRendererInterface
{
    #[Override]
    public function render(
        Theme $theme,
        Site $site,
        Page $page,
        ?Language $language = null,
        ?SiteDomain $siteDomain = null,
    ): SymfonyResponse {
        return $this->renderRecord($theme, $site, $page, $language, $siteDomain);
    }

    #[Override]
    public function renderRecord(
        Theme $theme,
        Site $site,
        Model&Pageable $record,
        ?Language $language = null,
        ?SiteDomain $siteDomain = null,
    ): SymfonyResponse {
        return resolve(FrontendState::class)->preserving(
            fn (): SymfonyResponse => $this->renderPreview($theme, $site, $record, $language, $siteDomain),
        );
    }

    /** @param  Model&Pageable<covariant Model>  $page */
    private function renderPreview(
        Theme $theme,
        Site $site,
        Model&Pageable $page,
        ?Language $language,
        ?SiteDomain $siteDomain,
    ): SymfonyResponse {
        $page->loadMissing(['layout', 'site.language', 'translations.language']);
        $site->loadMissing(['language', 'siteDomains']);

        $language ??= $site->language;
        $layout = $page->layout;

        abort_unless($language instanceof Language, SymfonyResponse::HTTP_NOT_FOUND);
        abort_unless($layout instanceof Layout, SymfonyResponse::HTTP_NOT_FOUND);

        // Static error pages and previews of unpublished changes supply a render-only copy.
        $suppliedTranslation = $page->relationLoaded('translation') ? $page->getRelation('translation') : null;
        $preserveTranslation = $suppliedTranslation instanceof Translation
            && ! $suppliedTranslation->exists
            && $suppliedTranslation->language_id === $language->getKey();

        $relations = [
            ...($page::hasPageHierarchy() ? ['ancestors.translations'] : []),
            'blueprint',
            'canonicalPage.pageUrls',
            'canonicalPage.blueprint',
            'image',
            'pageUrl' => fn (Relation $query): Relation => $this->enabledPageUrlForLanguage($query, $language),
            'pageUrl.siteDomain',
            'pageUrls.siteDomain.language',
            'translations.language',
        ];

        if (! $preserveTranslation) {
            $relations['translation'] = fn (Relation $query): Relation => $this->translationForLanguage($query, $language);
        }

        $page->load($relations);
        $page->loadMissing('translation.language');

        // The copy also stands in for its own language's stored words, so no view can mix the two.
        if ($preserveTranslation) {
            $page->setRelation('translations', $page->translations->map(
                static fn (Translation $translation): Translation => $translation->language_id === $suppliedTranslation->language_id ? $suppliedTranslation : $translation,
            ));
        }

        $this->seedPreviewContext($theme, $site, $page, $language, $layout, $siteDomain);
        $this->registerThemeViews($theme);

        $prepared = PrepareFrontendRenderAction::run(
            resolve(FrontendContextReader::class),
            new FrontendRenderContextData($page, $site, $language, $layout, $theme),
        );
        abort_unless($prepared->renderer !== null, SymfonyResponse::HTTP_SERVICE_UNAVAILABLE);

        try {
            $response = $prepared->renderer->render($prepared->renderContext);
            if ($response instanceof Responsable) {
                $response = $response->toResponse(request());
            }
        } catch (Throwable $throwable) {
            $missingView = $this->missingLayoutView($layout);

            throw $missingView === null
                ? $throwable
                : ThemeViewNotFoundException::forLayout($theme->key, $layout->name, $missingView, $throwable);
        }

        abort_unless($response instanceof SymfonyResponse, SymfonyResponse::HTTP_SERVICE_UNAVAILABLE);

        $response->headers->set('Content-Type', $response->headers->get('Content-Type', 'text/html; charset=UTF-8'));

        return $response;
    }

    /** @param  Model&Pageable<covariant Model>  $page */
    private function seedPreviewContext(
        Theme $theme,
        Site $site,
        Model&Pageable $page,
        Language $language,
        Layout $layout,
        ?SiteDomain $siteDomain,
    ): void {
        $site->setRelation('theme', $theme);
        $layout->setRelation('theme', $theme);
        $page->setRelation('site', $site);
        $page->setRelation('layout', $layout);

        resolve(FrontendState::class)
            ->reset()
            ->withSite($site)
            ->withLanguage($language)
            ->withPage($page)
            ->withLayout($layout)
            ->withTheme($theme)
            ->withParams([])
            ->withSlug(null)
            ->setFrontendData('renderAudience', FrontendRenderAudience::Preview);

        if ($siteDomain instanceof SiteDomain) {
            resolve(FrontendState::class)->withDomain($siteDomain);
            $site->setRelation('siteDomain', $siteDomain);
        }
    }

    /** The view that the layout names and this theme does not have. Every other fault stays what it is. */
    private function missingLayoutView(Layout $layout): ?string
    {
        foreach (['master_file', 'layout_file'] as $field) {
            $view = $layout->meta[$field] ?? null;

            if (is_string($view) && $view !== '' && ! view()->exists($view)) {
                return $view;
            }
        }

        return null;
    }

    private function registerThemeViews(Theme $theme): void
    {
        $paths = resolve(ThemeChainResolver::class)->resolve($theme);

        resolve(ThemeViewRegistrar::class)->register($paths, $theme->key);
    }

    /**
     * @param  Relation<PageUrl, Model, ?PageUrl>  $query
     * @return Relation<PageUrl, Model, ?PageUrl>
     */
    private function enabledPageUrlForLanguage(Relation $query, Language $language): Relation
    {
        return $query->where('language_id', $language->getKey())->whereNull('type')->enabled();
    }

    /**
     * @param  Relation<Translation, Model, ?Translation>  $query
     * @return Relation<Translation, Model, ?Translation>
     */
    private function translationForLanguage(Relation $query, Language $language): Relation
    {
        return $query->where('language_id', $language->getKey());
    }
}
