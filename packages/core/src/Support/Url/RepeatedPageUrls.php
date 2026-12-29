<?php

declare(strict_types=1);

namespace Capell\Core\Support\Url;

use Capell\Core\Models\PageUrl;
use Illuminate\Support\Collection;

/**
 * A site can hold one address several times for the same page: SQL lets a unique index repeat while `deleted_at` is
 * empty, and earlier versions wrote such rows. Only one of them is worth bringing back.
 */
final class RepeatedPageUrls
{
    /**
     * The page's own address before its redirects, switched on before switched off, then the oldest.
     *
     * @param  Collection<int, PageUrl>  $pageUrls
     * @return Collection<int, PageUrl>
     */
    public static function leaveOut(Collection $pageUrls): Collection
    {
        return $pageUrls
            ->sortBy(fn (PageUrl $pageUrl): array => [$pageUrl->status ? 0 : 1, $pageUrl->type === null ? 0 : 1, (int) $pageUrl->getKey()])
            ->unique(fn (PageUrl $pageUrl): string => implode('|', [
                $pageUrl->site_id,
                $pageUrl->language_id,
                $pageUrl->url,
                $pageUrl->pageable_type ?? 'without a page ' . $pageUrl->getKey(),
                $pageUrl->pageable_id,
            ]))
            ->values();
    }
}
