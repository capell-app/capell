<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Data\Redirects\RedirectTargetSuggestionData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;

/**
 * Recommends a published page in the same site and language for an address that answers not
 * found, with a confidence and a reason. Nothing leaves the application: every rule reads
 * Capell's own addresses.
 *
 * The rules, most certain first:
 * 1. History: the address was once a page's own address, or a deleted redirect sent it to a
 *    published page.
 * 2. Same address once case, trailing slash, file extension, `index` and query string are ignored.
 * 3. Same last path segment (slug) as a published page that moved elsewhere.
 * 4. Closest wording: shared words and similar spelling of the last segment.
 *
 * Only a page that would be served now is ever recommended: an enabled address of a published
 * page whose blueprint is enabled, on the same site and in the same language. One instance keeps
 * each site and language's published addresses, so a list of suggestions reads them once.
 */
final class SuggestRedirectTargetAction
{
    /** The most published addresses one site and language is compared against. */
    public const int MAX_CANDIDATES = 5000;

    /** The lowest score the closest-wording rule accepts, out of 100. */
    public const int MIN_SIMILARITY = 50;

    private const string EXTENSIONS = '/\.(html?|php\d?|aspx?|jsp|cfm|shtml)$/i';

    /** @var array<string, array<string, array{type: string, id: int}>> */
    private array $candidates = [];

    /** Lower case, no query, no trailing slash, file extension or `index`, single slashes. */
    public static function normalise(string $path): string
    {
        $path = mb_strtolower(rawurldecode(explode('#', explode('?', $path, 2)[0], 2)[0]));
        $path = rtrim((string) preg_replace('#/+#', '/', '/' . $path), '/');
        $path = (string) preg_replace(self::EXTENSIONS, '', $path);
        $path = (string) preg_replace('#/index$#', '', $path);

        return $path === '' ? '/' : $path;
    }

    public function execute(Site $site, Language $language, string $missingPath): ?RedirectTargetSuggestionData
    {
        $path = '/' . ltrim(explode('#', explode('?', trim($missingPath), 2)[0], 2)[0], '/');
        $candidates = $this->candidates($site, $language);
        unset($candidates[$path]);

        if ($candidates === []) {
            return null;
        }

        return $this->fromHistory($site, $language, $path, $candidates)
            ?? $this->fromNormalisedPath($path, $candidates)
            ?? $this->fromSlug($path, $candidates)
            ?? $this->fromWording($path, $candidates);
    }

    /**
     * The addresses of the site and language's published pages, for choosing a destination by hand.
     *
     * @return list<string>
     */
    public function publishedAddresses(Site $site, Language $language): array
    {
        return array_map(strval(...), array_keys($this->candidates($site, $language)));
    }

    /** @return list<string> */
    private static function words(string $path): array
    {
        $parts = preg_split('/[\/\-_.+\s]+/', self::normalise($path), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($parts, static fn (string $word): bool => mb_strlen($word) >= 2)));
    }

    private static function sharedWords(string $path, string $candidate): int
    {
        return count(array_intersect(self::words($path), self::words($candidate)));
    }

    private static function lastSegment(string $normalisedPath): string
    {
        $segments = explode('/', trim($normalisedPath, '/'));

        return end($segments);
    }

    /**
     * @param  array<string, array{type: string, id: int}>  $candidates
     */
    private function fromHistory(Site $site, Language $language, string $path, array $candidates): ?RedirectTargetSuggestionData
    {
        $former = PageUrl::query()
            ->withTrashed()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('url', $path)
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'pageable_type', 'pageable_id', 'type', 'target_url']);

        foreach ($former as $row) {
            if ($row->pageable_type !== null && $row->pageable_id !== null) {
                foreach ($candidates as $url => $page) {
                    if ($page['type'] === $row->pageable_type && $page['id'] === (int) $row->pageable_id) {
                        return new RedirectTargetSuggestionData($url, 95, (string) __('capell::redirect_suggestions.reason_former_page_address', ['url' => $url]));
                    }
                }
            }

            $target = $row->type === UrlTypeEnum::Redirect ? $row->target_url : null;

            if (is_string($target) && isset($candidates[$target])) {
                return new RedirectTargetSuggestionData($target, 85, (string) __('capell::redirect_suggestions.reason_former_redirect', ['url' => $target]));
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{type: string, id: int}>  $candidates
     */
    private function fromNormalisedPath(string $path, array $candidates): ?RedirectTargetSuggestionData
    {
        $normalised = self::normalise($path);

        foreach (array_keys($candidates) as $url) {
            if (self::normalise($url) === $normalised) {
                return new RedirectTargetSuggestionData($url, 90, (string) __('capell::redirect_suggestions.reason_same_address', ['url' => $url]));
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{type: string, id: int}>  $candidates
     */
    private function fromSlug(string $path, array $candidates): ?RedirectTargetSuggestionData
    {
        $slug = self::lastSegment(self::normalise($path));

        if ($slug === '') {
            return null;
        }

        $matches = array_values(array_filter(
            array_keys($candidates),
            static fn (string $url): bool => self::lastSegment(self::normalise($url)) === $slug,
        ));

        if ($matches === []) {
            return null;
        }

        // Several pages can share a slug under different parents: prefer the one sharing most words.
        usort($matches, static fn (string $a, string $b): int => [self::sharedWords($path, $b), $a] <=> [self::sharedWords($path, $a), $b]);

        return new RedirectTargetSuggestionData(
            $matches[0],
            count($matches) === 1 ? 80 : 70,
            (string) __('capell::redirect_suggestions.reason_same_slug', ['url' => $matches[0], 'slug' => $slug]),
        );
    }

    /**
     * @param  array<string, array{type: string, id: int}>  $candidates
     */
    private function fromWording(string $path, array $candidates): ?RedirectTargetSuggestionData
    {
        $words = self::words($path);
        $slug = self::lastSegment(self::normalise($path));

        if ($words === [] || $slug === '') {
            return null;
        }

        $best = null;
        $bestScore = 0.0;
        $bestShared = [];

        foreach (array_keys($candidates) as $url) {
            $candidateSlug = self::lastSegment(self::normalise($url));

            if ($candidateSlug === '') {
                continue;
            }

            $candidateWords = self::words($url);
            $shared = array_values(array_intersect($words, $candidateWords));
            $union = count(array_unique([...$words, ...$candidateWords]));
            $overlap = $union === 0 ? 0.0 : count($shared) / $union * 100;
            similar_text($slug, $candidateSlug, $spelling);
            $score = 0.6 * $overlap + 0.4 * $spelling;

            if ($score > $bestScore || ($score === $bestScore && $best !== null && $url < $best)) {
                $best = $url;
                $bestScore = $score;
                $bestShared = $shared;
            }
        }

        if ($best === null || $bestScore < self::MIN_SIMILARITY) {
            return null;
        }

        $reason = $bestShared === []
            ? (string) __('capell::redirect_suggestions.reason_similar_spelling', ['url' => $best])
            : (string) __('capell::redirect_suggestions.reason_shared_words', ['url' => $best, 'words' => implode(', ', $bestShared)]);

        return new RedirectTargetSuggestionData($best, max(1, min(65, (int) round($bestScore * 0.65))), $reason);
    }

    /**
     * The site and language's addresses that would be served now, keyed by address.
     *
     * @return array<string, array{type: string, id: int}>
     */
    private function candidates(Site $site, Language $language): array
    {
        $key = $site->getKey() . ':' . $language->getKey();

        if (isset($this->candidates[$key])) {
            return $this->candidates[$key];
        }

        $types = ResolvePublicPageableMorphTypesAction::run();

        if ($types === []) {
            return $this->candidates[$key] = [];
        }

        $rows = PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->whereNull('type')
            ->enabled()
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
            ->limit(self::MAX_CANDIDATES)
            ->get(['url', 'pageable_type', 'pageable_id']);

        $candidates = [];

        foreach ($rows as $row) {
            $candidates[$row->url] ??= ['type' => (string) $row->pageable_type, 'id' => (int) $row->pageable_id];
        }

        return $this->candidates[$key] = $candidates;
    }
}
