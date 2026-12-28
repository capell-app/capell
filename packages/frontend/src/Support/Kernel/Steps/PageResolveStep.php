<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Kernel\Steps;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\LoadCanonicalPageAction;
use Capell\Frontend\Actions\ResolvePublicPageRequestAction;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\FrontendWork;
use Capell\Frontend\Data\PageResolutionData;
use Capell\Frontend\Data\PublicPageResolutionInputData;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Http\CrawlerDetector;
use Capell\Frontend\Support\Logging\FrontendLogger;
use Capell\Frontend\Support\Routing\PageResolutionRouteMetadataApplier;
use Capell\Frontend\Support\Routing\PageRoute;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PageResolveStep
{
    private const string GONE_ATTRIBUTE = '_frontend_gone';

    public function __construct(
        private readonly FrontendLogger $logger,
        private readonly PageResolutionRouteMetadataApplier $routeMetadataApplier,
        private readonly CrawlerDetector $crawlers,
    ) {}

    /** Whether this request asked for the address of a deleted page, so its error page answers 410. */
    public static function answersGone(Request $request): bool
    {
        return $request->attributes->get(self::GONE_ATTRIBUTE) === true;
    }

    public function handle(FrontendWork $work, Closure $next): mixed
    {
        $site = $work->state->site();
        $language = $work->state->language();

        if (! $site instanceof Site || ! $language instanceof Language) {
            return $next($work);
        }

        $url = $work->state->effectiveUrl() ?? ($work->state->relativePath() ?? '/');
        $revisionPageId = $work->state->revisionPageId();

        // Only log resolving page if revisionPageId is present (diagnostic)
        if ($revisionPageId !== null) {
            $this->logger->debug('[Frontend] Resolving revision page', [
                'url' => $url,
                'site' => $site->id,
                'language' => $language->code,
                'revisionPageId' => $revisionPageId,
            ]);
        }

        $abortMissingForBot = $this->shouldAbortForBot($work);

        $resolution = ResolvePublicPageRequestAction::run(new PublicPageResolutionInputData(
            site: $site,
            language: $language,
            url: $url,
            revisionPageId: $revisionPageId,
            wildcardAlreadyAttempted: $work->request->attributes->get('_frontend_wildcard_attempted') === true,
            abortMissingForBot: $abortMissingForBot,
            request: $work->request,
            // A route of its own is found by its own path, so its page is shown there.
            redirectToOwnAddress: PageRoute::answers($work->request),
        ));

        if ($resolution->redirect instanceof RedirectResponse) {
            $work->setRedirect($resolution->redirect);

            return $work;
        }

        if ($resolution->attemptedWildcard) {
            $work->request->attributes->set('_frontend_wildcard_attempted', true);
        }

        $work->request->attributes->set(self::GONE_ATTRIBUTE, $resolution->gone);

        if ($resolution->gone && ! $resolution->page instanceof Pageable) {
            $work->setError(['status' => 410, 'message' => 'Page removed']);

            return $work;
        }

        if ($resolution->shouldAbort404 || ! $resolution->page instanceof Pageable) {
            // The plain answer is for this crawler alone. Stored by address, it would
            // replace the site's own not-found page for the next person who asks.
            if ($abortMissingForBot) {
                PrivateFrontendResponse::mark($work->request);
            }

            $this->set404($work);

            return $work;
        }

        $this->applyResolution($work, $resolution);

        return $next($work);
    }

    /**
     * The plain 404 keeps a flood of guessed addresses cheap on Core's own page route.
     * An address another route answers, such as llms.txt, robots.txt or a feed, exists
     * without a page behind it, so who asks never decides whether it is served.
     */
    private function shouldAbortForBot(FrontendWork $work): bool
    {
        if (! PageRoute::answers($work->request)) {
            return false;
        }

        $userAgent = $work->request->headers->get('User-Agent') ?? '';

        // An absent User-Agent used to fall through here as "not a bot"; keep
        // that behaviour so a header-stripping proxy still gets the soft path,
        // and defer the actual classification to the shared detector.
        return $userAgent !== '' && $this->crawlers->isCrawler($userAgent);
    }

    private function applyResolution(FrontendWork $work, PageResolutionData $resolution): void
    {
        if (! $resolution->page instanceof Pageable) {
            return;
        }

        // The page is read before a page cache starts to listen for the records a render reads, so it is
        // declared here. Otherwise a change to its words alone would leave its stored copy as it was.
        if ($resolution->page instanceof Model) {
            resolve(RenderedModelTracker::class)->track($resolution->page);
        }

        $site = $work->state->site();

        if ($site instanceof Site) {
            LoadCanonicalPageAction::run($resolution->page, $site);
        }

        $work->state->withPage($resolution->page);
        $work->state->markAsError($resolution->isErrorPage);

        if ($resolution->params !== []) {
            $work->state->withParams($resolution->params);
        }

        if ($resolution->slug !== null) {
            $work->state->withSlug($resolution->slug);
        }

        $this->routeMetadataApplier->apply($work->request, $resolution);
    }

    private function set404(FrontendWork $work): void
    {
        $work->setError(['status' => 404, 'message' => 'Page not found']);
    }
}
