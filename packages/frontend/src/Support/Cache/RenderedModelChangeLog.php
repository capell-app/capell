<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Frontend\Contracts\CapturesRenderedModelIdentities;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Throwable;

/**
 * Says which records changed after a stored render was started, so a stored
 * render that shows one of them is not used again.
 *
 * Each committed change takes the next number of one shared counter and writes
 * it against the changed record. A stored render keeps the number its request
 * opened with and the records it shows, and is current only while none of them
 * carries a higher number. A change therefore costs the same however many pages
 * show the record, and a render that read the old state before the change can
 * never pass for a current one, whenever it is stored.
 *
 * Most records are on no page, so a change is written only for a table that a
 * render has named. The first render to name a table marks it as shown, with
 * the next number, and is not used again: a change made while it was built may
 * have found the table unmarked and written nothing. A render is used only when
 * its request opened after every table it shows was marked. A mark that is lost
 * comes back with a higher number, so nothing stored before then is used.
 *
 * The numbers are read and written on the plain cache store: every server,
 * queue worker, port and command must see the same ones, with or without tags.
 *
 * @internal
 */
final class RenderedModelChangeLog
{
    /** Changed whenever a record that was out of public view may have come back. */
    private const string RETURNED = '*';

    private const string KEY_PREFIX = 'capell.cache.rendered-model-change.';

    /** The number of a table that is being marked: changes count from now on, and no render can be used yet. */
    private const int MARKING = PHP_INT_MAX;

    /** Longer than any render takes, so a change outlives every entry built before it. */
    private const int RENDER_ALLOWANCE_SECONDS = 3600;

    /** DynamoDB refuses to read more keys than this at once. */
    private const int KEYS_PER_READ = 100;

    /**
     * What every page loads needs no mark, so an empty cache fills at the
     * first visit. Settings fire no model events and have a refresh of their own.
     */
    private const array ON_EVERY_PAGE = [
        Blueprint::class, Language::class, Layout::class, Media::class, Page::class, PageUrl::class,
        Site::class, SiteDomain::class, Theme::class, Translation::class, SettingsProperty::class,
    ];

    /** @var array<string, true>|null */
    private ?array $onEveryPage = null;

    private ?int $openedAt = null;

    private bool $serving = false;

    private bool $reportsDates = true;

    private ?CapturesRenderedModelIdentities $tracker = null;

    public function __construct(
        private readonly CapellCacheManager $cache,
        private readonly RetrievedModelRecorder $recorder,
        private readonly UnfinishedClearings $unfinished,
    ) {}

    /**
     * A record is known by its table and key, so a class and the subclass that
     * replaces it, or its morph alias, are the same record.
     */
    public static function identity(string $table, int|string $key): string
    {
        return $table . ':' . $key;
    }

    public static function identityOf(Model $model): ?string
    {
        // A query that selects a few columns can leave the key out, and strict models throw when it is read.
        $key = $model->getAttributes()[$model->getKeyName()] ?? null;

        return is_int($key) || is_string($key) ? self::identity($model->getTable(), $key) : null;
    }

    public static function identityOfMorph(string $morphType, int|string $key): ?string
    {
        $modelClass = Relation::getMorphedModel($morphType) ?? $morphType;

        return is_a($modelClass, Model::class, true) ? self::identity((new $modelClass)->getTable(), $key) : null;
    }

    /**
     * Serve one public request, noting its opening number and every record it
     * loads. This starts before any content loads: a layout's widgets and their
     * records are read while the page is resolved, before its render is built,
     * and a change made in between must count as newer than what was read.
     *
     * A page rendered inside another request belongs to that request.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $serve
     * @return TResult
     */
    public function whileServing(Closure $serve): mixed
    {
        if ($this->serving) {
            return $serve();
        }

        // Between a commit and the clearing after it, or when that clearing never came, any copy may be old.
        if ($this->unfinished->areWaiting()) {
            return $this->serveWithoutCopies($serve);
        }

        $this->serving = true;
        $this->openedAt = $this->current();
        $this->recorder->start();
        $tracker = resolve(RenderedModelTracker::class);
        $this->tracker = $tracker instanceof CapturesRenderedModelIdentities ? $tracker : null;
        $this->tracker?->startCapturingIdentities();

        try {
            return $serve();
        } finally {
            $this->tracker?->stopCapturingIdentities();
            $this->tracker = null;
            $this->recorder->stop();
            $this->openedAt = null;
            $this->serving = false;
        }
    }

    /**
     * The number the request being served opened with, or null when it cannot
     * be read and nothing may be stored.
     */
    public function openedAt(): ?int
    {
        return $this->serving ? $this->openedAt : $this->current();
    }

    /**
     * Mark the tables a render shows, so changes to their records are written.
     *
     * @param  list<string>  $identities
     */
    public function markShown(array $identities): void
    {
        try {
            $unmarked = array_filter(
                $this->read($this->markKeysOf($identities)),
                static fn (?int $markedAt): bool => $markedAt === null || $markedAt === self::MARKING,
            );

            if ($unmarked === []) {
                return;
            }

            // In this order: a request that opens at the new number or later finds the tables marked already.
            Cache::store()->putMany(array_fill_keys(array_keys($unmarked), self::MARKING));
            $markedAt = $this->cache->incrementSharedCounter($this->counterKey());
            Cache::store()->putMany(array_fill_keys(array_keys($unmarked), $markedAt));
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * Note the records a package took from its own cache, and declared, before
     * the render being built: they fired no `retrieved` event. A render inside
     * another adds nothing, as the outer one has noted them.
     */
    public function noteDeclaredRecords(): void
    {
        if ($this->tracker instanceof CapturesRenderedModelIdentities && $this->recorder->depth() === 1) {
            $this->recorder->includeIdentities($this->tracker->stopCapturingIdentities());
            $this->tracker->startCapturingIdentities();
        }
    }

    /**
     * Clear for a record that was saved: with nothing changed on it, it was
     * still only saved, and has not reached a date.
     *
     * @param  Closure(): void  $clear
     */
    public function withoutReachedDates(Closure $clear): void
    {
        $reported = $this->reportsDates;
        $this->reportsDates = false;

        try {
            $clear();
        } finally {
            $this->reportsDates = $reported;
        }
    }

    public function reportsDates(): bool
    {
        return $this->reportsDates;
    }

    /**
     * Record a committed change, if a page can show it. A translation or media
     * file is part of the record that owns it, including when it is new and no
     * render names it yet. A record back in public view is always written: a
     * page may show its place empty, and so not name its table.
     */
    public function record(Model $model, bool $mayHaveReturned = false): void
    {
        $this->recordMany([$model], $mayHaveReturned);
    }

    /**
     * The records of one save get one number: they changed together.
     *
     * @param  list<Model>  $models
     */
    public function recordMany(array $models, bool $mayHaveReturned = false): void
    {
        $identities = [];

        foreach ($models as $model) {
            $identities[] = self::identityOf($model);
            $identities[] = $this->ownerIdentity($model);
        }

        if ($mayHaveReturned) {
            $identities[] = self::RETURNED;
        }

        $this->write(array_values(array_unique(array_filter($identities, is_string(...)))));
    }

    /** @param list<string> $identities */
    public function changedSince(array $identities, int $openedAt): bool
    {
        if (! $this->cache->storeIsAvailable()) {
            return true;
        }

        try {
            $marks = $this->markKeysOf($identities);
            $numbers = $this->read([$this->counterKey(), ...$marks]);

            foreach ($marks as $mark) {
                if (($numbers[$mark] ?? self::MARKING) > $openedAt) {
                    return true;
                }
            }

            if ($numbers[$this->counterKey()] === $openedAt) {
                return false;
            }

            return max([0, ...array_values($this->read(array_map($this->key(...), [self::RETURNED, ...$identities])))]) > $openedAt;
        } catch (Throwable $throwable) {
            report($throwable);

            return true;
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $serve
     * @return TResult
     */
    private function serveWithoutCopies(Closure $serve): mixed
    {
        $this->serving = true;
        $this->openedAt = null;

        try {
            return $this->cache->withoutStoredCopies($serve);
        } finally {
            $this->serving = false;
        }
    }

    /** @return array<string, true> */
    private function onEveryPage(): array
    {
        return $this->onEveryPage ??= array_fill_keys(array_map(
            static fn (string $model): string => (new $model)->getTable(),
            self::ON_EVERY_PAGE,
        ), true);
    }

    private function tableOf(string $identity): string
    {
        return substr($identity, 0, (int) strrpos($identity, ':'));
    }

    private function current(): ?int
    {
        if (! $this->cache->storeIsAvailable()) {
            return null;
        }

        try {
            $current = Cache::store()->get($this->counterKey());

            return is_numeric($current) ? (int) $current : $this->cache->incrementSharedCounter($this->counterKey());
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }

    /**
     * Where the tables of these records are marked, without those that need no mark.
     *
     * @param  list<string>  $identities
     * @return list<string>
     */
    private function markKeysOf(array $identities): array
    {
        $tables = array_diff_key(array_flip(array_map($this->tableOf(...), $identities)), $this->onEveryPage());

        return array_map($this->key(...), array_map(strval(...), array_keys($tables)));
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, int|null>
     */
    private function read(array $keys): array
    {
        $numbers = [];

        foreach (array_chunk($keys, self::KEYS_PER_READ) as $chunk) {
            foreach (Cache::store()->many($chunk) as $key => $number) {
                $numbers[$key] = is_numeric($number) ? (int) $number : null;
            }
        }

        return $numbers;
    }

    /** @param list<string> $identities */
    private function write(array $identities): void
    {
        if ($identities === [] || ! $this->cache->storeIsAvailable()) {
            return;
        }

        try {
            if (! in_array(self::RETURNED, $identities, true) && ! $this->isShown($identities)) {
                return;
            }

            $changedAt = $this->cache->incrementSharedCounter($this->counterKey());
            Cache::store()->putMany(array_fill_keys(array_map($this->key(...), $identities), $changedAt), $this->lifetime());
        } catch (Throwable $throwable) {
            ConcurrencyErrors::rethrow($throwable);
            // The change itself is already committed; a cache that is down must not fail it.
            report($throwable);
        }
    }

    /** @param list<string> $identities */
    private function isShown(array $identities): bool
    {
        foreach ($identities as $identity) {
            if (isset($this->onEveryPage()[$this->tableOf($identity)])) {
                return true;
            }
        }

        return array_filter($this->read($this->markKeysOf($identities)), is_int(...)) !== [];
    }

    private function ownerIdentity(Model $model): ?string
    {
        [$type, $key] = match (true) {
            $model instanceof Translation => [$model->getAttributes()['translatable_type'] ?? null, $model->getAttributes()['translatable_id'] ?? null],
            $model instanceof Media => [$model->getAttributes()['model_type'] ?? null, $model->getAttributes()['model_id'] ?? null],
            default => [null, null],
        };

        return is_string($type) && (is_int($key) || is_string($key)) ? self::identityOfMorph($type, $key) : null;
    }

    /** Null keeps the number for good, as an entry stored without an expiry is. */
    private function lifetime(): ?int
    {
        $ttl = config('capell.cache_ttl', 60);

        return is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl + self::RENDER_ALLOWANCE_SECONDS : null;
    }

    private function counterKey(): string
    {
        return self::KEY_PREFIX . 'counter.' . $this->scope();
    }

    private function key(string $identity): string
    {
        return self::KEY_PREFIX . $this->scope() . '.' . hash('xxh128', $identity);
    }

    private function scope(): string
    {
        $tag = config('capell.cache_tag', 'capell-app');

        return is_string($tag) ? $tag : 'capell-app';
    }
}
