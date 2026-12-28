<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\ResolveRenderableComponentAction;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Frontend\Data\PublicPageResultsContentData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\PastLastPageResponse;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\View\PublicModelMeta;
use Capell\Frontend\Support\View\PublicPageRelations;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Route as CurrentRoute;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Uri;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildPublicPageResultsContentDataAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly RenderHookRegistry $hooks) {}

    public function handle(?object $results, string $componentItem, ?string $noResultsText, bool $wireLinks, bool $withParent, bool $wireChildrenCount): PublicPageResultsContentData
    {
        $componentItem = ResolveRenderableComponentAction::run(RenderableTypeEnum::Asset, $componentItem);
        $count = $results ? (method_exists($results, 'total') ? $results->total() : (method_exists($results, 'count') ? $results->count() : 0)) : 0;
        if ($results === null) {
            $empty = true;
        } elseif (method_exists($results, 'isEmpty')) {
            $empty = $results->isEmpty();
        } else {
            throw new InvalidArgumentException('Page results must provide an isEmpty method.');
        }

        $hidden = is_iterable($results) ? ResolvePublicPageSummaryAction::make()->areTextsHidden($results) : [];
        $renderItem = fn (object $item, mixed $loop): string => $this->renderItem($item, $loop, $hidden[$loop->index] ?? null, $componentItem, $withParent, $wireChildrenCount);
        $renderedItems = $empty ? '' : Blade::render(<<<'BLADE'
            @foreach ($results as $item)
                {!! $renderItem($item, $loop) !!}
            @endforeach
            BLADE, ['results' => $results, 'renderItem' => $renderItem]);
        $renderedNoResults = $empty ? Blade::render('<x-capell::no-results>{{ $content }}</x-capell::no-results>', ['content' => RenderHtmlContentAction::run((string) $noResultsText)]) : '';
        if ($empty && $results instanceof LengthAwarePaginator && $results->total() > 0) {
            PastLastPageResponse::notePastLastPage(request());

            return new PublicPageResultsContentData((int) $count, true, '', $this->renderPastLastPage($results), '', pastLastPage: true);
        }

        if ($results instanceof LengthAwarePaginator && ! $empty && $results->currentPage() > 1) {
            PastLastPageResponse::noteEntries(request());
        }

        $renderedPagination = $results instanceof LengthAwarePaginator ? Blade::render(<<<'BLADE'
            <x-capell::pagination :$results :wire-links="$wireLinks" scroll-to-element="#main" class="my-6 mt-10 flex flex-col items-center justify-center gap-6 lg:mt-16 dark:text-white" />
            BLADE, ['results' => $results, 'wireLinks' => $wireLinks]) : '';

        return new PublicPageResultsContentData((int) $count, $empty, $renderedItems, $renderedNoResults, $renderedPagination);
    }

    /** The list has entries, but the address asks for a page after the last one. */
    private function renderPastLastPage(LengthAwarePaginator $results): string
    {
        $link = sprintf(
            '<a class="underline" href="%s">%s</a>',
            e($this->firstPageUrl($results)),
            e(__('capell-frontend::messages.first_page_link')),
        );
        $sentence = __('capell-frontend::messages.past_last_page', ['page' => $results->currentPage(), 'link' => $link]);

        return Blade::render('<x-capell::no-results>{{ $content }}</x-capell::no-results>', ['content' => new HtmlString($sentence)]);
    }

    private function firstPageUrl(LengthAwarePaginator $results): string
    {
        $url = Route::current() instanceof CurrentRoute ? resolve('paginateroute')->pageUrl(1) : $results->url(1);
        $pageName = method_exists($results, 'getPageName') ? $results->getPageName() : 'page';

        // The address keeps its other choices, such as a filter, but not the page number that led here.
        return (string) Uri::of($url)->withoutQuery([$pageName]);
    }

    private function renderItem(object $item, mixed $loop, ?bool $hidden, string $componentItem, bool $withParent, bool $wireChildrenCount): string
    {
        $author = PublicPageRelations::loaded($item, 'creator');
        $image = PublicPageRelations::loaded($item, 'image');
        $parent = $withParent ? PublicPageRelations::loaded($item, 'parent') : null;
        $pageUrl = PublicPageRelations::loaded($item, 'pageUrl');
        $translation = PublicPageRelations::loaded($item, 'translation');
        $squareImage = (bool) PublicModelMeta::get($item, 'square_image', false);
        $publishDatePosition = PublicModelMeta::get($translation, 'publish_date_position', 'top');

        $before = $this->hooks->renderAll(RenderHookLocation::BeforeResult, $item);
        $count = $wireChildrenCount ? ($item->children_count ?? null) : null;
        $publishDate = method_exists($item, 'getPublishDate') ? $item->getPublishDate() : null;
        $summary = ResolvePublicPageSummaryAction::run($item, $hidden);
        $title = $translation->title ?? null;
        $url = PublicPageRelations::loadedUrl($pageUrl);
        $renderedItem = Blade::render(<<<'BLADE'
            <x-dynamic-component
                :component="$componentItem" :$loop :asset="$item" :$author :$count :$image
                :link-text="__('capell-frontend::generic.read_more')" :$parent :publish-date="$publishDate"
                :$summary :$title :$url :square-image="$squareImage" :with-summary="true" :with-author="true"
                :publish-date-position="$publishDatePosition" role="listitem"
            />
            BLADE, ['componentItem' => $componentItem, 'loop' => $loop, 'item' => $item, 'author' => $author, 'count' => $count, 'image' => $image, 'parent' => $parent, 'publishDate' => $publishDate, 'summary' => $summary, 'title' => $title, 'url' => $url, 'squareImage' => $squareImage, 'publishDatePosition' => $publishDatePosition]);

        return $before . $renderedItem . $this->hooks->renderAll(RenderHookLocation::AfterResult, $item);
    }
}
