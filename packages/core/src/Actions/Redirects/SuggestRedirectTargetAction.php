<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;

/**
 * Suggests where a missing address should redirect: a published page with the same last path
 * segment (slug), or else the nearest parent address that is a published page. The home page is
 * never suggested, since sending a missing address there hides the problem.
 *
 * Only an enabled address of a page that would be served now (published, blueprint enabled and
 * accessible) on the same site and in the same language is ever suggested. One instance keeps
 * each site and language's published addresses, so a list of suggestions reads them once.
 */
final class SuggestRedirectTargetAction
{
    /** @var array<string, array<string, string>> published addresses by site and language, keyed by lower-case address */
    private array $addresses = [];

    public function execute(Site $site, Language $language, string $missingPath): ?string
    {
        $published = $this->publishedAddresses($site, $language);
        $path = mb_strtolower('/' . trim(explode('?', $missingPath, 2)[0], '/'));
        $segments = explode('/', trim($path, '/'));
        $slug = (string) end($segments);
        unset($published[$path]);

        if ($slug !== '') {
            foreach ($published as $lower => $address) {
                if (str_ends_with($lower, '/' . $slug)) {
                    return $address;
                }
            }
        }

        while (count($segments) > 1) {
            array_pop($segments);
            $parent = '/' . implode('/', $segments);

            if (isset($published[$parent])) {
                return $published[$parent];
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function publishedAddresses(Site $site, Language $language): array
    {
        $key = $site->getKey() . ':' . $language->getKey();

        if (isset($this->addresses[$key])) {
            return $this->addresses[$key];
        }

        $types = ResolvePublicPageableMorphTypesAction::run();
        $addresses = [];

        if ($types !== []) {
            $urls = PageUrl::query()
                ->where('site_id', $site->getKey())
                ->where('language_id', $language->getKey())
                ->whereNull('type')
                ->enabled()
                ->where('url', '!=', '/')
                ->whereIn('pageable_type', $types)
                ->whereHasMorph(
                    'pageable',
                    $types,
                    fn (BuilderContract $query): BuilderContract => $query
                        ->where('site_id', $site->getKey())
                        ->whereHas('blueprint', fn (BuilderContract $blueprint): BuilderContract => $blueprint->enabled()->accessible())
                        ->publishedDate(),
                )
                ->orderBy('id')
                ->pluck('url');

            foreach ($urls as $url) {
                $addresses[mb_strtolower((string) $url)] ??= (string) $url;
            }
        }

        return $this->addresses[$key] = $addresses;
    }
}
