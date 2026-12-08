<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Redirects;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;

/**
 * The public address of a redirect's old URL: on the site domain for the redirect's
 * language, or the site's default domain when that language has none. A trailing
 * wildcard is dropped, so a prefix rule opens its prefix.
 */
final class RedirectSourceUrl
{
    public static function for(PageUrl $redirect): ?string
    {
        $domain = self::domain($redirect);

        if (! $domain instanceof SiteDomain) {
            return null;
        }

        $path = $redirect->url;

        if (str_ends_with($path, '/*')) {
            $path = mb_substr($path, 0, -2);
        }

        return mb_rtrim($domain->full_url, '/') . '/' . mb_ltrim($path, '/');
    }

    private static function domain(PageUrl $redirect): ?SiteDomain
    {
        $domain = $redirect->getRelationValue('siteDomain');

        if ($domain instanceof SiteDomain) {
            return $domain;
        }

        $site = $redirect->getRelationValue('site');

        if (! $site instanceof Site) {
            return null;
        }

        $default = $site->getRelationValue('defaultDomain');

        return $default instanceof SiteDomain ? $default : null;
    }
}
