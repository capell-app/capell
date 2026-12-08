<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Redirects;

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectSuggestionDismissal;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The missing addresses visitors reached most over recent days, each with the published page
 * recommended for it ({@see SuggestRedirectTargetAction}), busiest first.
 *
 * The counts are Core's not-found counts ({@see ReadActivityRangeAction::notFoundPaths()}). Core
 * keeps a requested path only when it is an address the site itself published, such as a deleted
 * page's or a deleted redirect's address ({@see ActivityNotFoundSubject}); anything else a visitor
 * typed is counted without its path and so cannot be listed here. An address is left out once
 * anything answers it again (a page, an alias or a redirect, enabled or not, since the editor
 * already decides about those in the redirects list) and once an editor dismissed it.
 *
 * The list is cached for a few minutes per set of sites and locale; creating redirects or
 * dismissing a suggestion clears it ({@see self::forget()}).
 */
final readonly class ListRedirectSuggestionsAction
{
    public const int DEFAULT_DAYS = 30;

    public const int DEFAULT_LIMIT = 50;

    private const int CACHE_SECONDS = 600;

    private const string CACHE_VERSION_KEY = 'capell:redirect-suggestions:version';

    public function __construct(
        private ReadActivityRangeAction $activity,
        private SuggestRedirectTargetAction $matcher,
    ) {}

    /** Clears every cached list, after a redirect was created or a suggestion dismissed. */
    public static function forget(): void
    {
        Cache::forever(self::CACHE_VERSION_KEY, (int) Cache::get(self::CACHE_VERSION_KEY, 0) + 1);
    }

    /**
     * @param  list<int>  $siteIds  the sites the caller may see
     * @return list<RedirectSuggestionData>
     */
    public function execute(array $siteIds, int $days = self::DEFAULT_DAYS, int $limit = self::DEFAULT_LIMIT): array
    {
        if ($siteIds === [] || $days < 1 || $limit < 1) {
            return [];
        }

        sort($siteIds);
        $key = 'capell:redirect-suggestions:' . (int) Cache::get(self::CACHE_VERSION_KEY, 0) . ':' . app()->getLocale() . ':' . $days . ':' . $limit . ':' . implode(',', $siteIds);

        /** @var list<array{site_id: int, language_id: int, url: string, hits: int, last_seen_on: string|null, target_url: string|null, confidence: int|null, reason: string|null}> $rows */
        $rows = Cache::remember($key, self::CACHE_SECONDS, fn (): array => array_map(
            static fn (RedirectSuggestionData $suggestion): array => $suggestion->toArray(),
            $this->build($siteIds, $days, $limit),
        ));

        return array_map(RedirectSuggestionData::fromArray(...), $rows);
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<RedirectSuggestionData>
     */
    private function build(array $siteIds, int $days, int $limit): array
    {
        $lastDay = CarbonImmutable::now('UTC')->startOfDay();
        $firstDay = $lastDay->subDays($days - 1);
        $missing = [];

        $sites = Site::query()->whereKey($siteIds)->with('languages')->get();

        foreach ($sites as $site) {
            foreach ($site->languages as $language) {
                if (! is_string($language->code)) {
                    continue;
                }

                if ($language->code === '') {
                    continue;
                }

                // Read past the limit: some of the busiest may already be answered or dismissed.
                $paths = $this->activity->notFoundPaths([(int) $site->getKey()], $language->code, $firstDay, $lastDay, $limit * 2)['paths'];
                $counts = array_column($paths, 'count', 'path');

                if ($counts === []) {
                    continue;
                }

                $urls = array_map(strval(...), array_keys($counts));
                $answered = $this->answered($site, $language, $urls);
                $lastSeen = $this->lastSeen($site, $language->code, $urls, $firstDay);

                foreach ($counts as $url => $hits) {
                    $url = (string) $url;

                    if (isset($answered[mb_strtolower($url)])) {
                        continue;
                    }

                    $missing[] = [$site, $language, $url, (int) $hits, $lastSeen[$url] ?? null];
                }
            }
        }

        usort($missing, static fn (array $a, array $b): int => [$b[3], $a[2]] <=> [$a[3], $b[2]]);

        return array_map(
            fn (array $row): RedirectSuggestionData => new RedirectSuggestionData(
                siteId: (int) $row[0]->getKey(),
                languageId: (int) $row[1]->getKey(),
                url: $row[2],
                hits: $row[3],
                lastSeenOn: $row[4],
                suggestion: $this->matcher->execute($row[0], $row[1], $row[2]),
            ),
            array_slice($missing, 0, $limit),
        );
    }

    /**
     * The addresses something answers again, or an editor dismissed, keyed in lower case so a
     * collation-equal spelling counts too.
     *
     * @param  list<string>  $urls
     * @return array<string, true>
     */
    private function answered(Site $site, Language $language, array $urls): array
    {
        $answered = PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->whereIn('url', $urls)
            ->pluck('url')
            ->merge(RedirectSuggestionDismissal::query()
                ->where('site_id', $site->getKey())
                ->where('language_id', $language->getKey())
                ->whereIn('url', $urls)
                ->pluck('url'));

        return array_fill_keys($answered->map(static fn (mixed $url): string => mb_strtolower((string) $url))->all(), true);
    }

    /**
     * The last UTC day each address was counted, from the daily rows and the raw buckets.
     *
     * @param  list<string>  $urls
     * @return array<string, string>
     */
    private function lastSeen(Site $site, string $language, array $urls, CarbonImmutable $firstDay): array
    {
        $lastSeen = [];

        $days = ActivitySubjectDay::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
            ->whereIn('subject_key', $urls)
            ->where('day', '>=', $firstDay->toDateString())
            ->groupBy('subject_key')
            ->selectRaw('subject_key, MAX(day) AS last_day')
            ->toBase()
            ->get();

        foreach ($days as $row) {
            $lastSeen[(string) $row->subject_key] = substr((string) $row->last_day, 0, 10);
        }

        $buckets = ActivityBucket::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
            ->whereIn('subject_key', $urls)
            ->where('bucket_started_at', '>=', $firstDay)
            ->groupBy('subject_key')
            ->selectRaw('subject_key, MAX(bucket_started_at) AS last_bucket')
            ->toBase()
            ->get();

        foreach ($buckets as $row) {
            $day = CarbonImmutable::parse((string) $row->last_bucket, 'UTC')->toDateString();
            $key = (string) $row->subject_key;
            $lastSeen[$key] = max($lastSeen[$key] ?? $day, $day);
        }

        return $lastSeen;
    }
}
