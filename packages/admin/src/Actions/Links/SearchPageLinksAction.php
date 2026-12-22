<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Links;

use Capell\Admin\Data\Links\PageLinkData;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds a site's pages by title for the link box.
 *
 * @method static list<PageLinkData> run(string $search, int $siteId, ?int $languageId = null)
 */
final class SearchPageLinksAction
{
    use AsFake;
    use AsObject;

    private const int LIMIT = 20;

    /** @return list<PageLinkData> */
    public function handle(string $search, int $siteId, ?int $languageId = null): array
    {
        $title = '%' . trim($search) . '%';
        $titled = SiteAccess::current()->query(Translation::class)
            ->where('translatable_type', (new Page)->getMorphClass())
            ->when($languageId !== null, static fn (Builder $translations): Builder => $translations->where('language_id', $languageId))
            ->whereLike('title', $title)
            ->select('translatable_id');

        return array_values(BuildLinkablePagesQueryAction::run($siteId, $languageId)
            ->where(static fn (Builder $named): Builder => $named
                ->whereLike($named->qualifyColumn('name'), $title)
                ->orWhereIn($named->getModel()->getQualifiedKeyName(), $titled))
            ->limit(self::LIMIT)
            ->get()
            ->map(static fn (Page $page): PageLinkData => PageLinkData::fromLinkablePage($page))
            ->all());
    }
}
