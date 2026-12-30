<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Enums\PublishStatusEnum;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

/**
 * Describes the homepage of the site that was just installed: `editable` when it is
 * published and Admin can open it, `present_unverified` when it is published without an
 * edit URL, `draft` when it exists but is not live, `missing` when that site has no
 * homepage (or there is no site or pages table yet), and `unavailable` when the state
 * cannot be read or the install address does not match a site.
 *
 * @method static string run(?string $siteUrl = null)
 */
final class ResolveInstallFirstPageStatusAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $siteUrl = null): string
    {
        try {
            if (! Schema::hasTable(TableName::resolve('pages')) || ! Schema::hasTable(TableName::resolve('sites'))) {
                return 'missing';
            }

            $siteId = ResolveInstalledSiteIdAction::run($siteUrl);

            if ($siteId === false) {
                return 'missing';
            }

            if ($siteId === null) {
                return 'unavailable';
            }

            $page = Page::query()->with('blueprint')->where('site_id', $siteId)->homePage()->first();

            if (! $page instanceof Page) {
                return 'missing';
            }

            if ($page->publishStatus !== PublishStatusEnum::published) {
                return 'draft';
            }

            return $this->editUrl($page) !== null
                ? 'editable'
                : 'present_unverified';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    /**
     * Admin may have been required by this very install, so its routes can be
     * unregistered in the installing process even though the page is live and
     * editable once the application boots. That is an unverified page, not an
     * unreadable state.
     */
    private function editUrl(Page $page): ?string
    {
        try {
            return GetEditPageResourceUrlAction::run($page);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}
