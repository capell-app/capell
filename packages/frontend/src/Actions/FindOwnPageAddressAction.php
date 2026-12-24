<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\Translations\ResolveLanguageFallbackChainAction;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Url\PageUrlSpelling;
use Capell\Frontend\Data\OwnPageAddressData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds the address a page is published at when a path spells it differently,
 * so each page has one address for search engines and stored copies.
 *
 * One query reads every address the path could mean, and PageUrlSpelling
 * decides, so the answer is the same on every database. The part of a path
 * that a wildcard page reads as its own keeps the case it was typed in, and
 * is encoded the way a browser sends it.
 *
 * @method static OwnPageAddressData|null run(Site $site, Language $language, string $url)
 */
final class FindOwnPageAddressAction
{
    use AsFake;
    use AsObject;

    /** How many parents of a path may be a wildcard page, as in ResolvePublicPageRequestAction. */
    private const int WILDCARD_DEPTH = 2;

    public function handle(Site $site, Language $language, string $url): ?OwnPageAddressData
    {
        $parents = $this->parents($url);
        $rows = $this->rows($site, $language, [$url, ...array_keys($parents)]);

        if ($rows->isEmpty()) {
            return null;
        }

        $address = $this->pageAddress($rows, $language, $url);

        if ($address !== null) {
            return PageUrlSpelling::isOwn($address, $url) ? null : new OwnPageAddressData(PageUrlSpelling::encoded($address));
        }

        foreach ($parents as $parent => $rest) {
            $row = $rows->first(static fn (PageUrl $row): bool => $row->language_id === $language->getKey() && PageUrlSpelling::matches($row->url, $parent));

            if ($row instanceof PageUrl) {
                $base = str_ends_with($row->url, '/*') ? substr($row->url, 0, -2) : $row->url;
                $own = rtrim(PageUrlSpelling::encoded($base), '/') . '/' . PageUrlSpelling::withoutEndSpaces(PageUrlSpelling::encoded($rest));

                return $own === $url ? null : new OwnPageAddressData(
                    $own,
                    isWildcard: true,
                    onlyLastPartDiffers: str_starts_with($url, rtrim(PageUrlSpelling::encoded($base), '/') . '/'),
                );
            }
        }

        return null;
    }

    /**
     * The page's address in the requested language first, then in the languages
     * it falls back to. An exact address always wins over another spelling.
     *
     * @param  Collection<int, PageUrl>  $rows
     */
    private function pageAddress(Collection $rows, Language $language, string $url): ?string
    {
        $order = array_flip(ResolveLanguageFallbackChainAction::run($language));

        return $rows
            ->filter(static fn (PageUrl $row): bool => PageUrlSpelling::matches($row->url, $url))
            ->sortBy(static fn (PageUrl $row): array => [
                PageUrlSpelling::isOwn($row->url, $url) ? 0 : 1,
                $order[$row->language_id] ?? count($order),
                $row->id,
            ])
            ->first()
            ?->url;
    }

    /**
     * The addresses a wildcard page above this path could have, nearest first,
     * each with the rest of the path as it was typed.
     *
     * @return array<string, string>
     */
    private function parents(string $url): array
    {
        $segments = PageUrlSpelling::segments($url);
        $parents = [];

        for ($depth = 1; $depth <= self::WILDCARD_DEPTH && $depth < count($segments); $depth++) {
            $parent = '/' . implode('/', array_slice($segments, 0, -$depth));
            $rest = implode('/', array_slice($segments, -$depth));
            $parents[$parent . '/*'] = $rest;

            if (count($segments) - $depth === 1) {
                $parents[$parent] = $rest;
            }
        }

        return $parents;
    }

    /**
     * @param  list<string>  $paths
     * @return Collection<int, PageUrl>
     */
    private function rows(Site $site, Language $language, array $paths): Collection
    {
        $values = array_values(array_unique(array_merge(...array_map(PageUrlSpelling::lookupValues(...), $paths))));

        if ($values === []) {
            return new Collection;
        }

        // MySQL's own comparison ignores case already, and can use the index on the address.
        $comparesWithoutCase = in_array(CapellDatabase::for(new PageUrl)->family(), [DatabaseFamily::MySql, DatabaseFamily::MariaDb], true);

        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->whereIn('language_id', ResolveLanguageFallbackChainAction::run($language))
            ->when(
                $comparesWithoutCase,
                static fn (Builder $query): Builder => $query->whereIn('url', $values),
                static fn (Builder $query): Builder => $query->whereIn(DB::raw('LOWER(' . $query->getQuery()->getGrammar()->wrap('url') . ')'), $values),
            )
            ->enabled()
            ->orderBy('id')
            ->get(['id', 'site_id', 'language_id', 'url', 'type', 'status']);
    }
}
