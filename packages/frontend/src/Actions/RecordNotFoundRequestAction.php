<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Enums\ConsentCategory;
use Capell\Core\Enums\ConsentDecision;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Core\Support\Privacy\DefaultConsentDecisionProvider;
use Capell\Frontend\Support\Http\CrawlerDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Counts a public request the site answered with its not-found page in Core's activity
 * buckets, under the same rules as the page-view beacon: collection on, not a crawler, no
 * refusal, Global Privacy Control or Do Not Track, and with undecided consent only under the
 * first-party counter. It keeps an aggregate count per path and nothing that identifies the
 * visitor. Counting never changes or fails the response.
 */
final readonly class RecordNotFoundRequestAction
{
    public function __construct(
        private ActivitySettingsReader $settings,
        private CrawlerDetector $crawlers,
        private ConsentDecisionProvider $consent,
        private ConsentSettings $consentSettings,
        private RecordNotFoundActivityAction $record,
    ) {}

    /** Counts the resolved site-relative path, with the domain mount already removed. */
    public function execute(Request $request, Site $site, Language $language, string $relativePath): void
    {
        try {
            if (! $request->isMethod('GET')
                || ! $this->settings->collectionEnabled()
                || $this->crawlers->isCrawler($request->userAgent())
                || ! $this->mayCount($request)
                || $this->rateLimited($request)
            ) {
                return;
            }

            $code = $language->code;

            if (! is_string($code) || $code === '') {
                return;
            }

            $this->record->execute($site, $code, $relativePath);
        } catch (Throwable $throwable) {
            Log::warning('Capell not-found activity collection failed.', [
                'exception' => $throwable::class,
            ]);
        }
    }

    private function mayCount(Request $request): bool
    {
        if (DefaultConsentDecisionProvider::hasOptOutSignal($request)) {
            return false;
        }

        try {
            $decision = $this->consent->decide(ConsentCategory::Analytics->value, $request);
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        return $decision === ConsentDecision::Granted
            || ($decision === ConsentDecision::Undecided && $this->consentSettings->firstPartyCounterEnabled());
    }

    /** Its own budget, so a visitor's broken links never use up their page-view beacon's. */
    private function rateLimited(Request $request): bool
    {
        $key = 'capell-activity-not-found:' . hash_hmac('sha256', $request->ip() ?? 'unknown', (string) config('app.key'));
        $limit = max(1, (int) config('capell.analytics.rate_limit_per_minute', 30));

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }
}
