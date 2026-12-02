<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;

/**
 * The bucket subject for a request the site answered with its not-found page.
 *
 * Anyone can request any path, the counter runs without consent, and no rule about a path's
 * shape can tell `/patients/jane-smith` from `/old-pricing`. So a requested path is never
 * stored as typed. It is stored only when it is a trusted literal: an address the site itself
 * published, which Core keeps as a {@see PageUrl} row for the site (a page's address, a
 * former address left as a redirect when its slug changed, a manual redirect, or a disabled
 * or trashed one). The key stored is that row's own `url`, never the request's spelling. Any
 * other not-found request counts under {@see ActivitySource::OTHER}, so the day's total stays
 * true while nothing a visitor typed is kept.
 *
 * The set of keys is bounded by the site's own addresses, so a flood of invented paths adds
 * to one `(other)` row and no more.
 */
final class ActivityNotFoundSubject
{
    /** The longest path looked up: the `page_urls.url` and `activity_buckets.subject_key` length. */
    public const int MAX_PATH_LENGTH = 191;

    /** The key to count a requested path under: the site's own address for it, or other. */
    public static function storableKey(Site $site, string $path): string
    {
        $path = explode('?', $path, 2)[0];
        $path = $path === '/' ? '/' : (rtrim($path, '/') ?: '/');

        if (strlen($path) > self::MAX_PATH_LENGTH) {
            return ActivitySource::OTHER;
        }

        $url = PageUrl::query()
            ->withTrashed()
            ->where('site_id', $site->getKey())
            ->where('url', $path)
            ->orderBy('id')
            ->value('url');

        // Collation-equivalent addresses can coexist (disabled, trashed or in other languages).
        // Use the oldest stored spelling, never the visitor's. The reader and rollup reconcile
        // historical spellings when that row is edited or a different matching row becomes oldest.
        return is_string($url) ? $url : ActivitySource::OTHER;
    }
}
