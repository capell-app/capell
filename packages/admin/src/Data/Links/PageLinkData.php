<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Links;

use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Spatie\LaravelData\Data;

/** A page a writer can link to, with the address visitors use for it. */
final class PageLinkData extends Data
{
    public function __construct(
        public readonly int $pageId,
        public readonly string $title,
        public readonly string $address,
        public readonly bool $isLive,
    ) {}

    /** Expects the page to come from BuildLinkablePagesQueryAction, which loads what is read here. */
    public static function fromLinkablePage(Page $page): self
    {
        $title = $page->translations->first()?->title;
        $pageUrl = $page->pageUrls->first();

        return new self(
            pageId: (int) $page->getKey(),
            title: is_string($title) && $title !== '' ? $title : $page->name,
            address: self::addressOf($pageUrl),
            isLive: $page->publishVisibilityState() === PublishVisibilityStateEnum::published,
        );
    }

    /** From the root of the site, so the link still works when the site's domain changes. */
    private static function addressOf(?PageUrl $pageUrl): string
    {
        $path = parse_url(PageUrlPresenter::displayUrl($pageUrl), PHP_URL_PATH);

        return '/' . ltrim(is_string($path) ? $path : '', '/');
    }
}
