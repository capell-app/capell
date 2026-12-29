<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds the site an install created, by the address it was installed at.
 *
 * @method static int|false|null run(?string $siteUrl = null)
 */
final class ResolveInstalledSiteIdAction
{
    use AsFake;
    use AsObject;

    /**
     * @return int|false|null the installed site's id, false when no site exists, null when it cannot be identified
     */
    public function handle(?string $siteUrl): int|false|null
    {
        if (! Site::query()->exists()) {
            return false;
        }

        $host = is_string($siteUrl) ? parse_url($siteUrl, PHP_URL_HOST) : null;

        if (is_string($host) && $host !== '') {
            $path = trim((string) parse_url((string) $siteUrl, PHP_URL_PATH), '/');
            $siteIds = SiteDomain::query()
                ->where('domain', strtolower($host))
                ->get(['site_id', 'path'])
                ->filter(fn (SiteDomain $domain): bool => trim((string) $domain->path, '/') === $path)
                ->pluck('site_id')
                ->unique();

            return $siteIds->count() === 1 ? (int) $siteIds->first() : null;
        }

        $siteIds = Site::query()->pluck('id');

        return $siteIds->count() === 1 ? (int) $siteIds->first() : null;
    }
}
