<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolvePageCreationSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(int|string|null $siteId = null): ?Site
    {
        $siteId ??= request()->integer('site_id') ?: request()->integer('site')
            ?: session()->get('capell.current_site_id');

        $access = SiteAccess::current();
        $site = $access->site(is_numeric($siteId) ? (int) $siteId : null);

        if ($site instanceof Site) {
            return $site;
        }

        // With no default site in reach (an editor limited to one non-default site), the only
        // site they can use is still the answer: the page form hides the Site field in that case.
        $sites = $access->query(Site::class)->limit(2)->get();

        return $sites->count() === 1 ? $sites->first() : null;
    }
}
