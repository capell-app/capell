<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The address of the demo's own home page. A theme's demo is a small site beside the person's own pages, so its
 * home page is not at `/`. Null when there is no such page: the demo then has no single address to send people to.
 *
 * @method static string|null run(string $siteUrl)
 */
final class ResolveInstallDemoUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(string $siteUrl): ?string
    {
        try {
            $siteId = ResolveInstalledSiteIdAction::run($siteUrl);

            if (! is_int($siteId)) {
                return null;
            }

            $page = Page::query()
                ->where('site_id', $siteId)
                ->publishedDate()
                ->homePage()
                ->whereHas('pageUrls')
                ->whereDoesntHave('pageUrls', fn (Builder $urls): Builder => $urls->where('url', '/'))
                ->latest('id')
                ->first();

            $url = $page?->pageUrls()->orderBy('id')->first();

            return $url instanceof PageUrl ? $url->fullUrl() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
