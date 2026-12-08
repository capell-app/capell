<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects\Support;

use Capell\Admin\Actions\Redirects\TestRedirectAction;
use Capell\Admin\Data\Redirects\RedirectTestResultData;
use Capell\Admin\Enums\RedirectTestOutcomeEnum;
use Filament\Notifications\Notification;

/** Turns redirect test results into the notification the editor sees. */
final class RedirectTestNotification
{
    /** Most redirects one bulk test requests, so the request stays within a page load's time. */
    public const int BULK_LIMIT = 25;

    /** Problem addresses named in a bulk summary before it stops listing them. */
    private const int SUMMARY_URLS = 5;

    public static function forResult(RedirectTestResultData $result): Notification
    {
        $notification = Notification::make()
            ->title(self::title($result->outcome))
            ->body(self::body(self::lines($result)));

        return match ($result->outcome) {
            RedirectTestOutcomeEnum::Works => $notification->success(),
            RedirectTestOutcomeEnum::Loop, RedirectTestOutcomeEnum::Blocked, RedirectTestOutcomeEnum::ErrorPage => $notification->danger()->persistent(),
            default => $notification->warning()->persistent(),
        };
    }

    /**
     * @param  list<array{url: string, result: RedirectTestResultData}>  $results
     */
    public static function forSummary(array $results, int $skipped): Notification
    {
        $problems = array_values(array_filter($results, static fn (array $item): bool => ! $item['result']->outcome->works()));
        $works = count($results) - count($problems);
        $lines = [trans_choice('capell-admin::redirects.test_summary_works', $works, ['count' => $works])];

        if ($problems !== []) {
            $urls = array_map(
                static fn (array $item): string => $item['url'] . ' (' . self::title($item['result']->outcome) . ')',
                array_slice($problems, 0, self::SUMMARY_URLS),
            );

            if (count($problems) > self::SUMMARY_URLS) {
                $urls[] = '…';
            }

            $lines[] = trans_choice('capell-admin::redirects.test_summary_problems', count($problems), [
                'count' => count($problems),
                'urls' => implode(', ', $urls),
            ]);
        }

        if ($skipped > 0) {
            $lines[] = (string) __('capell-admin::redirects.test_summary_skipped', ['count' => $skipped, 'limit' => self::BULK_LIMIT]);
        }

        $notification = Notification::make()
            ->title(trans_choice('capell-admin::redirects.test_summary_title', count($results), ['count' => count($results)]))
            ->body(self::body($lines));

        return $problems === [] && $skipped === 0
            ? $notification->success()
            : $notification->warning()->persistent();
    }

    public static function title(RedirectTestOutcomeEnum $outcome): string
    {
        return (string) match ($outcome) {
            RedirectTestOutcomeEnum::Works => __('capell-admin::redirects.test_result_works'),
            RedirectTestOutcomeEnum::ErrorPage => __('capell-admin::redirects.test_result_error_page'),
            RedirectTestOutcomeEnum::NotRedirecting => __('capell-admin::redirects.test_result_not_redirecting'),
            RedirectTestOutcomeEnum::Loop => __('capell-admin::redirects.test_result_loop'),
            RedirectTestOutcomeEnum::TooManyHops => __('capell-admin::redirects.test_result_too_many_hops'),
            RedirectTestOutcomeEnum::Blocked => __('capell-admin::redirects.test_result_blocked'),
            RedirectTestOutcomeEnum::Unreachable => __('capell-admin::redirects.test_result_unreachable'),
            RedirectTestOutcomeEnum::NoDomain => __('capell-admin::redirects.test_result_no_domain'),
        };
    }

    /** @return list<string> */
    private static function lines(RedirectTestResultData $result): array
    {
        if ($result->outcome === RedirectTestOutcomeEnum::NoDomain) {
            return [(string) __('capell-admin::redirects.test_line_no_domain')];
        }

        $lines = [(string) __('capell-admin::redirects.test_line_tested', ['url' => $result->testedUrl])];

        if ($result->statusCode !== null) {
            $lines[] = (string) __('capell-admin::redirects.test_line_status', ['status' => $result->statusCode]);
        }

        if ($result->location !== null) {
            $lines[] = (string) __('capell-admin::redirects.test_line_location', ['location' => $result->location]);
        }

        if ($result->finalUrl !== null && in_array($result->outcome, [RedirectTestOutcomeEnum::Works, RedirectTestOutcomeEnum::ErrorPage], true)) {
            $lines[] = $result->finalStatusCode !== null
                ? (string) __('capell-admin::redirects.test_line_final', ['url' => $result->finalUrl, 'status' => $result->finalStatusCode])
                : (string) __('capell-admin::redirects.test_line_final_unknown', ['url' => $result->finalUrl]);
        }

        $lines[] = (string) __('capell-admin::redirects.test_line_hops', ['count' => $result->hops]);

        $advice = match ($result->outcome) {
            RedirectTestOutcomeEnum::Loop => (string) __('capell-admin::redirects.test_line_loop', ['url' => $result->finalUrl]),
            RedirectTestOutcomeEnum::TooManyHops => (string) __('capell-admin::redirects.test_line_too_many_hops', ['count' => $result->hops]),
            RedirectTestOutcomeEnum::Blocked => (string) __('capell-admin::redirects.test_line_blocked', ['host' => $result->blockedHost]),
            RedirectTestOutcomeEnum::Unreachable => (string) __('capell-admin::redirects.test_line_unreachable', ['seconds' => TestRedirectAction::TIMEOUT_SECONDS]),
            RedirectTestOutcomeEnum::NotRedirecting => (string) __('capell-admin::redirects.test_line_not_redirecting'),
            default => null,
        };

        if (is_string($advice)) {
            $lines[] = $advice;
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private static function body(array $lines): string
    {
        // Filament sanitises the body as HTML; each line is escaped first.
        return implode('<br>', array_map(static fn (string $line): string => e($line), $lines));
    }
}
