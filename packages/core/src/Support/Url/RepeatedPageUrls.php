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
     * What was deleted last, for a restore undoes that; then the page's own address before its redirects, switched on
     * before switched off, then the oldest.
     *
     * @param  Collection<int, PageUrl>  $pageUrls
     * @return Collection<int, PageUrl>
     */
    public static function leaveOut(Collection $pageUrls): Collection
    {
        return $pageUrls
            ->groupBy(fn (PageUrl $pageUrl): string => implode('|', [
                $pageUrl->site_id,
                $pageUrl->language_id,
                $pageUrl->url,
                $pageUrl->pageable_type ?? 'without a page ' . $pageUrl->getKey(),
                $pageUrl->pageable_id,
            ]))
            ->map(fn (Collection $repeated): PageUrl => self::deletedLast($repeated)
                ->sortBy(fn (PageUrl $pageUrl): array => [$pageUrl->status ? 0 : 1, $pageUrl->type === null ? 0 : 1, (int) $pageUrl->getKey()])
                ->firstOrFail())
            ->values();
    }

    /**
     * Repeated addresses deleted together stand one second apart each, because the table refuses the same second twice.
     *
     * @param  Collection<int, PageUrl>  $repeated
     * @return Collection<int, PageUrl>
     */
    private static function deletedLast(Collection $repeated): Collection
    {
        $last = $repeated->max(fn (PageUrl $pageUrl): int => (int) $pageUrl->deleted_at?->getTimestamp());

        return $repeated->filter(fn (PageUrl $pageUrl): bool => (int) $pageUrl->deleted_at?->getTimestamp() > (int) $last - $repeated->count());
    }
}
