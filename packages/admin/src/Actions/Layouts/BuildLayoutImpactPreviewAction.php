<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Layouts;

use Capell\Admin\Actions\EditorImpact\BuildEditorImpactConsequencesAction;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\EditorImpact\EditorImpactPageData;
use Capell\Core\Data\EditorImpact\EditorImpactPreviewData;
use Capell\Core\Data\EditorImpact\EditorImpactUrlData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Impact\ImpactPlanFingerprint;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildLayoutImpactPreviewAction
{
    use AsFake;
    use AsObject;

    public function handle(Layout $layout, bool $includeConsequences = false): ?EditorImpactPreviewData
    {
        if (! $this->canUpdateLayout($layout)) {
            return null;
        }

        return $this->previewFor(
            $layout,
            fn (Builder $query): Builder => $query->where('layout_id', $layout->getKey()),
            $includeConsequences,
        );
    }

    /**
     * Lists the accessible, viewable pages the constraint selects, as the editor impact preview for $target.
     * Every registered kind of page counts, whether or not it extends Core's own page.
     *
     * @param  Closure(Builder<Model&Pageable<Model>>): Builder<Model&Pageable<Model>>  $constrain
     */
    public function previewFor(Model $target, Closure $constrain, bool $includeConsequences = false): EditorImpactPreviewData
    {
        /** @var Collection<int, Model&Pageable<Model>> $pages */
        $pages = collect();

        foreach (CapellCore::getPageVariationModels() as $pageClass) {
            if (! is_a($pageClass, Pageable::class, true)) {
                continue;
            }

            /** @var class-string<Model&Pageable<Model>> $pageClass */
            $pages = $pages->merge(
                $constrain(SiteAccess::current()->scope(
                    SiteAccess::current()->query($pageClass),
                ))
                    ->with([
                        'site',
                        'pageUrls.language',
                        'pageUrls.siteDomain',
                    ])
                    ->get()
                    ->filter(fn (Model&Pageable $page): bool => Gate::allows('view', $page)),
            );
        }

        $impactPages = $pages
            ->map(fn (Model&Pageable $page): EditorImpactPageData => $this->pageData($page))
            ->sortBy(fn (EditorImpactPageData $page): string => $page->site . '|' . $page->name . '|' . $page->type)
            ->values();

        $preview = new EditorImpactPreviewData(
            pageCount: $impactPages->count(),
            siteCount: $pages->pluck('site_id')->unique()->count(),
            localeCount: $impactPages
                ->flatMap(fn (EditorImpactPageData $page): array => $page->locales)
                ->unique()
                ->count(),
            pages: array_values($impactPages->all()),
        );

        $preview = $preview->withFingerprint(
            ImpactPlanFingerprint::for($target, $preview->planPayload()),
        );

        if ($includeConsequences) {
            $preview->consequences = BuildEditorImpactConsequencesAction::run($target);
        }

        return $preview;
    }

    /** @param  Model&Pageable<Model>  $page */
    private function pageData(Model&Pageable $page): EditorImpactPageData
    {
        $site = $page->getRelation('site');
        $urls = collect($page->pageUrls)
            ->filter(fn (PageUrl $pageUrl): bool => $pageUrl->status && ! $pageUrl->isRedirect())
            ->map(fn (PageUrl $pageUrl): EditorImpactUrlData => new EditorImpactUrlData(
                locale: $this->locale($pageUrl),
                url: $this->publicUrl($pageUrl),
                languageName: $this->languageName($pageUrl),
            ))
            ->sortBy(fn (EditorImpactUrlData $url): string => $url->locale . '|' . $url->url)
            ->values();

        return new EditorImpactPageData(
            name: (string) $page->getAttribute('name'),
            type: class_basename($page),
            site: $site instanceof Site
                ? (string) $site->getAttribute('name')
                : (string) __('capell-admin::generic.layout_impact_preview_unknown_site'),
            locales: array_values($urls->pluck('locale')->unique()->values()->all()),
            urls: array_values($urls->all()),
        );
    }

    private function publicUrl(PageUrl $pageUrl): string
    {
        $url = PageUrlPresenter::displayUrl($pageUrl);
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return preg_replace('#/{2,}#', '/', $url) ?? $url;
        }

        $originalPath = (string) ($parts['path'] ?? '');
        $path = preg_replace('#/{2,}#', '/', $originalPath) ?? $originalPath;
        $authority = $parts['host'];

        if (isset($parts['port'])) {
            $authority .= ':' . $parts['port'];
        }

        return $parts['scheme'] . '://' . $authority . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    private function locale(PageUrl $pageUrl): string
    {
        $language = $pageUrl->getRelation('language');
        $locale = $language->getAttribute('locale') ?: $language->getAttribute('code');

        return is_string($locale) && $locale !== ''
            ? $locale
            : (string) $language->getAttribute('name');
    }

    private function languageName(PageUrl $pageUrl): ?string
    {
        $name = $pageUrl->getRelation('language')->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function canUpdateLayout(Layout $layout): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows('update', $layout)) {
            return false;
        }

        return SiteAccess::forActor($actor)->canUseLayout($layout);
    }
}
