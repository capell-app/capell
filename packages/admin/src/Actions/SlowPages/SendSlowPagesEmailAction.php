<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\SlowPages;

use Capell\Admin\Actions\Notifications\ResolveAdminNotificationRecipientsAction;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Notifications\SlowPagesNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Models\SlowPageDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells administrators by email about pages that became slow, or clearly slower than when they were last named.
 * At most once a week, and not at all when there is nothing new.
 */
final class SendSlowPagesEmailAction
{
    use AsFake;
    use AsObject;

    public const string SENT_CACHE_KEY = 'capell-admin.slow-pages.email-sent';

    /** Fewer slow visits than this may be the first ones after an update, which are slow everywhere. */
    private const int LEAST_TIMES = 3;

    /** The slowest ones are enough for a message; a crawler can make every page of a large site slow in one night. */
    private const int MOST_PAGES = 500;

    /** Clearly slower: a quarter more than the last time it was named. */
    private const float WORSE = 1.25;

    /** A little under a week, so a scheduler that runs a minute early does not skip one. */
    private const int PAUSE_SECONDS = 6 * 86400;

    public function __construct(private readonly ListSlowPagesAction $slowPages) {}

    /** @return int People written to. */
    public function handle(): int
    {
        $pages = collect($this->slowPages->handle(self::MOST_PAGES, self::LEAST_TIMES));

        if ($pages->isEmpty() || $this->sentThisWeek()) {
            return 0;
        }

        $known = $this->lastReported($pages);
        $news = $pages->filter(static fn (SlowPageData $page): bool => ! $known->has($page->key)
            || $page->usualMilliseconds >= (int) $known->get($page->key) * self::WORSE)->values();

        // Keeps what is known of a page that stays slow, after the line it was written on is gone.
        $pages->whereNotIn('key', $news->pluck('key'))
            ->each(fn (SlowPageData $page) => $this->remember($page, min($page->usualMilliseconds, (int) $known->get($page->key))));

        if ($news->isEmpty()) {
            return 0;
        }

        $sent = $this->send(array_values($news->all()));

        if ($sent > 0) {
            Cache::put(self::SENT_CACHE_KEY, true, self::PAUSE_SECONDS);
            $now = CarbonImmutable::now()->getTimestamp();
            $news->each(fn (SlowPageData $page) => $this->remember($page, $page->usualMilliseconds, $now));
        }

        return $sent;
    }

    /** @param  list<SlowPageData>  $news */
    private function send(array $news): int
    {
        $sent = 0;

        foreach (ResolveAdminNotificationRecipientsAction::run(AdminNotificationGroupEnum::SlowPages) as $recipient) {
            try {
                $address = method_exists($recipient, 'routeNotificationFor')
                    ? $recipient
                    : Notification::route('mail', $recipient->getAttribute('email'));

                // In the language of the one who reads it, not that of the scheduler.
                Notification::send($address, new SlowPagesNotification($news)->locale(AccountEmail::locale($recipient)));
                $sent++;
            } catch (Throwable $throwable) {
                // One address that fails must not keep the message from the others.
                report($throwable);
            }
        }

        return $sent;
    }

    /** The database remembers it where the cache was cleared, and the cache where the page was marked as mended since. */
    private function sentThisWeek(): bool
    {
        if (Cache::has(self::SENT_CACHE_KEY)) {
            return true;
        }

        return SlowPageDay::query()->where('reported_at', '>', CarbonImmutable::now()->getTimestamp() - self::PAUSE_SECONDS)->exists();
    }

    /**
     * @param  Collection<int, SlowPageData>  $pages
     * @return Collection<string, int>
     */
    private function lastReported(Collection $pages): Collection
    {
        return $pages->pluck('key')->chunk(500)->flatMap(static fn (Collection $keys): Collection => SlowPageDay::query()
            ->whereIn('subject_key', $keys)
            ->whereNotNull('reported_ms')
            ->orderBy('id')
            ->pluck('reported_ms', 'subject_key'));
    }

    private function remember(SlowPageData $page, int $milliseconds, ?int $reportedAt = null): void
    {
        SlowPageDay::query()
            ->where('subject_key', $page->key)
            ->where('day', '>=', SlowPageDay::windowStart())
            ->update(['reported_ms' => $milliseconds, ...($reportedAt === null ? [] : ['reported_at' => $reportedAt])]);
    }
}
