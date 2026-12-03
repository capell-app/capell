<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Actions\Activity\RecordActivityVisitorAction;
use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\ConsentCategory;
use Capell\Core\Enums\ConsentDecision;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Activity\ActivityClickSubject;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Core\Support\Privacy\DefaultConsentDecisionProvider;
use Capell\Core\Support\Url\UrlPathNormalizer;
use Capell\Frontend\Support\Http\CrawlerDetector;
use Capell\Frontend\Support\Loader\SiteLoader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

final class ActivityBeaconController
{
    public function __construct(
        private readonly ActivitySettingsReader $settings,
        private readonly RecordActivityBucketAction $record,
        private readonly RecordActivityVisitorAction $recordVisitor,
        private readonly CrawlerDetector $crawlers,
        private readonly ConsentDecisionProvider $consent,
        private readonly ConsentSettings $consentSettings,
        private readonly RecordActivitySourceAction $recordSource,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $subjectType = $request->input('type');
        $subject = is_string($subjectType) ? ActivityBucketSubjectEnum::tryFrom($subjectType) : null;

        if (! in_array($subject, [ActivityBucketSubjectEnum::PageView, ActivityBucketSubjectEnum::Click], true)) {
            return response()->json([], 204);
        }

        if (! $this->settings->collectionEnabled() || $this->crawlers->isCrawler($request->userAgent())) {
            return response()->json([], 204);
        }

        // Granted analytics records the page view and the visitor marker. Undecided records
        // only the aggregate count, and only under the first-party counter setting.
        $analytics = $this->analyticsDecision($request);
        $countsWithoutConsent = $analytics === ConsentDecision::Undecided && $this->consentSettings->firstPartyCounterEnabled();

        if (($analytics !== ConsentDecision::Granted && ! $countsWithoutConsent) || $this->rateLimited($request)) {
            return response()->json([], 204);
        }

        try {
            $path = $request->input('path');

            if (! is_string($path)
                || $path === ''
                || strlen($path) > 191
                || ! str_starts_with($path, '/')
                || str_contains($path, '?')
                || str_contains($path, '#')
            ) {
                return response()->json([], 204);
            }

            $clickNames = $subject === ActivityBucketSubjectEnum::Click ? $this->clickNames($request) : [];

            if ($subject === ActivityBucketSubjectEnum::Click && $clickNames === []) {
                return response()->json([], 204);
            }

            $siteDomain = $this->resolveSiteDomain($request, $path);
            $site = $siteDomain->site;
            $pageUrl = PageUrl::query()
                ->where('site_id', $site->getKey())
                ->where('language_id', $siteDomain->language_id ?? $site->language_id)
                ->where('url', $this->pagePath($path))
                ->whereNull('type')
                ->enabled()
                ->with(['language', 'pageable'])
                ->first();

            if (! $pageUrl instanceof PageUrl || ! $pageUrl->pageable instanceof Page) {
                return response()->json([], 204);
            }

            if (! $pageUrl->pageable->shouldLogVisit()) {
                return response()->json([], 204);
            }

            $language = $pageUrl->language?->code;

            if ($language === null || $language === '') {
                return response()->json([], 204);
            }

            if ($subject === ActivityBucketSubjectEnum::Click) {
                $keys = array_map(
                    static fn (string $name): string => ActivityClickSubject::storableKey((int) $pageUrl->getKey(), $name),
                    $this->servedDestinations($site, $clickNames),
                );

                foreach ($this->withinPageNameLimit($site, $language, (int) $pageUrl->getKey(), $keys) as $key) {
                    $this->record->execute($site, $language, $subject, $key);
                }

                return response()->json([], 204);
            }

            $this->record->execute($site, $language, $subject, (string) $pageUrl->getKey());
            $this->recordArrivalSources($request, $site, $language);

            // A visitor marker is a pseudonymous identifier, so it needs granted analytics
            // on top of every gate above.
            if ($analytics === ConsentDecision::Granted) {
                $this->recordVisitor->execute($site, $language, $request->ip(), $request->userAgent());
            }

            return response()->json([], 204);
        } catch (Throwable $throwable) {
            Log::warning('Capell activity collection failed.', [
                'exception' => $throwable::class,
            ]);

            return response()->json([], 204);
        }
    }

    /**
     * Where the visit arrived from, which the beacon sends only with a document's first page
     * view. It is recorded under the same consent gates as that page view, as a daily total
     * with no visitor link. A referrer that is this site itself is not an arrival, and a value
     * {@see ActivitySource} refuses is dropped rather than stored.
     */
    private function recordArrivalSources(Request $request, Site $site, string $language): void
    {
        $source = $request->input('source');

        if (! is_array($source)) {
            return;
        }

        $referrer = ActivitySource::referrerKey($source['referrer'] ?? null);

        if ($referrer !== null && ! $this->isOwnHost($request, $site, $referrer)) {
            $this->recordSource->execute($site, $language, ActivitySourceTypeEnum::Referrer, $referrer);
        }

        $campaign = ActivitySource::campaignKey(
            $source['utm_source'] ?? null,
            $source['utm_medium'] ?? null,
            $source['utm_campaign'] ?? null,
        );

        if ($campaign !== null) {
            $this->recordSource->execute($site, $language, ActivitySourceTypeEnum::Campaign, $campaign);
        }
    }

    /** Whether a host is the requested host or one of the site's domains, with or without `www.`. */
    private function isOwnHost(Request $request, Site $site, string $host): bool
    {
        $bare = static fn (string $name): string => (string) preg_replace('~\Awww\.~', '', rtrim(strtolower($name), '.'));
        $own = [$bare($request->getHost())];

        foreach ($site->siteDomains as $siteDomain) {
            if (is_string($siteDomain->domain) && $siteDomain->domain !== '') {
                $own[] = $bare($siteDomain->domain);
            }
        }

        return in_array($bare($host), $own, true);
    }

    /**
     * The batch's valid click names, in order. A name a genuine beacon could never send is
     * dropped rather than stored, so a crafted request cannot record free text; a batch over
     * the limit is refused whole.
     *
     * @return list<string>
     */
    private function clickNames(Request $request): array
    {
        $names = $request->input('names');

        if (! is_array($names) || ! array_is_list($names) || count($names) > ActivityClickSubject::MAX_NAMES) {
            return [];
        }

        return array_values(array_filter(
            array_map(ActivityClickSubject::normalise(...), $names),
            static fn (?string $name): bool => $name !== null,
        ));
    }

    /**
     * A path in the spelling page addresses are stored and resolved in, so a browser's
     * `%c3%a9`, an unencoded `é` or a `%3A` for a stored `:` still finds its page, as it
     * does when the page is served.
     */
    private function pagePath(string $path): string
    {
        return UrlPathNormalizer::canonicalEncoding(rtrim($path, '/') ?: '/');
    }

    /**
     * A same-site path is kept only when it is the address of one of the site's pages: any
     * other path can carry a token or a person's name (`/password/reset/…`, `/users/jane`),
     * and a forged beacon could otherwise store any path it liked. Such a click counts as
     * `link`. Other names pass through unchanged.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function servedDestinations(Site $site, array $names): array
    {
        $normalise = $this->pagePath(...);
        $paths = array_values(array_unique(array_map(
            $normalise,
            array_filter($names, static fn (string $name): bool => str_starts_with($name, '/')),
        )));

        if ($paths === []) {
            return $names;
        }

        $served = array_flip(array_map(strval(...), PageUrl::query()
            ->where('site_id', $site->getKey())
            ->whereIn('url', $paths)
            ->whereNull('type')
            ->enabled()
            ->pluck('url')
            ->all()));

        return array_map(
            static fn (string $name): string => str_starts_with($name, '/')
                ? (isset($served[$normalise($name)]) ? $normalise($name) : 'link')
                : $name,
            $names,
        );
    }

    /**
     * The click keys that may be counted now: every key the page's current bucket already
     * holds, and new keys only while the bucket has room for them.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function withinPageNameLimit(Site $site, string $language, int $pageUrlId, array $keys): array
    {
        $seen = array_flip(array_map(strval(...), ActivityBucket::query()
            ->where('site_id', $site->getKey())
            ->where('language', $language)
            ->where('subject_type', ActivityBucketSubjectEnum::Click)
            ->where('bucket_started_at', RecordActivityBucketAction::bucketStart()->toDateTimeString())
            ->where('subject_key', 'like', $pageUrlId . ' %')
            ->pluck('subject_key')
            ->all()));
        $kept = [];

        foreach ($keys as $key) {
            if (! isset($seen[$key])) {
                if (count($seen) >= ActivityClickSubject::MAX_NAMES_PER_PAGE_BUCKET) {
                    continue;
                }

                $seen[$key] = true;
            }

            $kept[] = $key;
        }

        return $kept;
    }

    private function resolveSiteDomain(Request $request, string $path = '/'): SiteDomain
    {
        $url = $request->getSchemeAndHttpHost() . (str_starts_with($path, '/') ? $path : '/' . $path);
        $resolution = ResolveSiteDomainAction::run(
            SiteRequestTargetData::fromUrl($url),
            SiteLoader::getSites(),
        );
        $siteDomain = $resolution?->siteDomain;
        throw_if(! $siteDomain instanceof SiteDomain || ! $siteDomain->site instanceof Site, RuntimeException::class, 'Activity site could not be resolved.');

        return $siteDomain;
    }

    /**
     * A Global Privacy Control or Do Not Track signal refuses the counter whatever the provider
     * decides, as the browser beacon does. A provider that cannot decide is treated as a
     * refusal, never as consent.
     */
    private function analyticsDecision(Request $request): ConsentDecision
    {
        if (DefaultConsentDecisionProvider::hasOptOutSignal($request)) {
            return ConsentDecision::Denied;
        }

        try {
            return $this->consent->decide(ConsentCategory::Analytics->value, $request);
        } catch (Throwable $throwable) {
            report($throwable);

            return ConsentDecision::Denied;
        }
    }

    private function rateLimited(Request $request): bool
    {
        $ip = $request->ip() ?? 'unknown';
        $key = 'capell-activity:' . hash_hmac('sha256', $ip, (string) config('app.key'));
        $limit = max(1, (int) config('capell.analytics.rate_limit_per_minute', 30));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }
}
