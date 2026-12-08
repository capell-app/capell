<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Suggests where a missing address should redirect: a published page with the same last path
 * segment (slug), or else the nearest parent address that is a published page. The home page is
 * never suggested, since sending a missing address there hides the problem.
 *
 * Only an enabled address of a page that would be served now (published, blueprint enabled and
 * accessible) on the same site and in the same language is ever suggested. Each missing address
 * is looked up directly: one query for the slug and, when that finds nothing, one for its parents.
 */
final class SuggestRedirectTargetAction
{
    public function execute(Site $site, Language $language, string $missingPath): ?string
    {
        $path = mb_strtolower('/' . trim(explode('?', $missingPath, 2)[0], '/'));
        $segments = explode('/', trim($path, '/'));
        $slug = (string) end($segments);

        if ($slug !== '') {
            $match = $this->published($site, $language)
                ->whereRaw("LOWER(url) LIKE ? ESCAPE '!'", ['%/' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $slug)])
                ->where(DB::raw('LOWER(url)'), '!=', $path)
                ->orderBy('id')
                ->value('url');

            if ($match !== null) {
                return (string) $match;
            }
        }

        $parents = [];

        while (count($segments) > 1) {
            array_pop($segments);
            $parents[] = '/' . implode('/', $segments);
        }

        if ($parents === []) {
            return null;
        }

        $found = [];

        foreach ($this->published($site, $language)->whereIn(DB::raw('LOWER(url)'), $parents)->orderBy('id')->pluck('url') as $url) {
            $found[mb_strtolower((string) $url)] ??= (string) $url;
        }

        foreach ($parents as $parent) {
            if (isset($found[$parent])) {
                return $found[$parent];
            }
        }

        return null;
    }

    /** @return Builder<PageUrl> */
    private function published(Site $site, Language $language): Builder
    {
        $types = ResolvePublicPageableMorphTypesAction::run();

        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->whereNull('type')
            ->enabled()
            ->where('url', '!=', '/')
            ->whereIn('pageable_type', $types)
            ->when($types !== [], fn (Builder $query): Builder => $query->whereHasMorph(
                'pageable',
                $types,
                fn (BuilderContract $pageable): BuilderContract => $pageable
                    ->where('site_id', $site->getKey())
                    ->whereHas('blueprint', fn (BuilderContract $blueprint): BuilderContract => $blueprint->enabled()->accessible())
                    ->publishedDate(),
            ));
    }
}
