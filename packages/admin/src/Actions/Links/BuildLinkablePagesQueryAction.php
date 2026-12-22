<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Links;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The pages of one site that the signed-in person may see and link to: those the Pages
 * list shows them, with an address in the language they are writing in.
 *
 * @method static Builder<Page> run(int $siteId, ?int $languageId = null)
 */
final class BuildLinkablePagesQueryAction
{
    use AsFake;
    use AsObject;

    /** @return Builder<Page> */
    public function handle(int $siteId, ?int $languageId = null): Builder
    {
        $user = auth()->user();
        $access = SiteAccess::current();
        $query = $access->query(Page::class);

        if (! $user instanceof User || ! $user->can('viewAny', Page::class)) {
            return $query->whereRaw('1 = 0');
        }

        $languageId ??= $access->query(Site::class)->whereKey($siteId)->value('language_id');
        $ownAddress = static fn (BuilderContract $url): BuilderContract => $url
            ->whereNull('type')
            ->where('status', true)
            ->where('language_id', $languageId);

        return $query
            ->whereIn($query->getModel()->getQualifiedKeyName(), PageResource::listKitQuery()->select((new Page)->getQualifiedKeyName()))
            ->where($query->qualifyColumn('site_id'), $siteId)
            // A page type can be limited to some roles; the page policy lets only a super admin past that.
            ->unless($access->isGlobal(), static fn (Builder $pages): Builder => $pages->accessibleByUser($user))
            ->whereHas('pageUrls', $ownAddress)
            ->with([
                'pageUrls' => $ownAddress,
                'pageUrls.siteDomain',
                'translations' => static fn (BuilderContract $translation): BuilderContract => $translation->where('language_id', $languageId),
            ])
            ->orderBy($query->qualifyColumn('name'))
            ->orderBy($query->getModel()->getQualifiedKeyName());
    }
}
