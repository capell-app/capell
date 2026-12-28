<?php

declare(strict_types=1);

use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\AfterSaveStep;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\Frontend\Observers\ErrorPageModelInvalidationObserver;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\FrontendCacheInvalidationObserver;
use Capell\Frontend\Support\Cache\PageCacheInvalidator;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Cache\RenderedModelChangeLog;
use Capell\Frontend\Support\ModelServing\CapturingRenderedModelTracker;
use Capell\Frontend\Tests\Fixtures\ApplicationOrder;
use Capell\Frontend\Tests\Fixtures\PublicNotice;
use Capell\Frontend\Tests\Fixtures\PublicNoticeBoard;
use Capell\Frontend\Tests\Fixtures\RecordingRenderedModelTracker;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/** A site with one published home page. */
function noticeSite(string $domain): Site
{
    $language = Language::query()->where('code', 'en')->first() ?? Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->language($language)->withTranslations(languages: $language, siteDomainData: [
        'domain' => $domain, 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->createOne();

    Page::factory()->site($site)->home()->published()
        ->withTranslations(languages: $language, slug: '/')
        ->create(['meta' => null]);

    return $site;
}

/** A visit by a new worker: nothing is left in memory from the one before. */
function noticeWords(string $url = 'http://notices.test/'): string
{
    app()->forgetScopedInstances();
    resolve(CapellCacheManager::class)->flushLocalCache();

    $html = (string) test()->get($url)->assertOk()->getContent();

    return preg_match('~<aside>(.*?)</aside>~s', $html, $found) === 1 ? $found[1] : 'no board';
}

/** @param array<string, mixed> $attributes */
function notice(array $attributes = []): PublicNotice
{
    return PublicNotice::query()->create([
        'words' => 'Old words', 'visible_from' => now()->subDay(), ...$attributes,
    ]);
}

/**
 * A page has shown a notice before, so notices are marked as a kind of record
 * pages show. The first render ever to show one is not used again.
 */
function noticesShownBefore(): void
{
    $first = notice();
    noticeWords();
    $first->forceDelete();
    test()->board->builds = 0;
}

/** Use another kind of cache store, with a directory of its own to delete afterwards. */
function useCacheStore(string $store): string
{
    if ($store === 'database') {
        foreach (['cache' => 'value', 'cache_locks' => 'owner'] as $table => $column) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, static function (TableBlueprint $blueprint) use ($column): void {
                    $blueprint->string('key')->primary();
                    $blueprint->mediumText($column);
                    $blueprint->integer('expiration');
                });
            }
        }
    }

    $directory = storage_path('framework/cache/shown-record-changes-' . getmypid());
    config(['cache.default' => $store, 'cache.stores.file.path' => $directory, 'cache.stores.file.lock_path' => $directory]);
    Cache::forgetDriver($store);
    Cache::flush();

    return $directory;
}

/** @return list<string> Everything the work asked of the cache and the database, in order. */
function costOf(Closure $work): array
{
    $cost = [];
    Event::listen([RetrievingKey::class, RetrievingManyKeys::class, WritingKey::class, WritingManyKeys::class], static function (object $event) use (&$cost): void {
        $cost[] = class_basename($event);
    });
    DB::listen(static function (QueryExecuted $query) use (&$cost): void {
        $cost[] = strtok($query->sql, ' ') . (str_contains($query->sql, 'cache') ? ' cache' : '');
    });
    $work();

    return $cost;
}

/** @return ArrayObject<int, FrontendSurrogateKeysInvalidated> What is announced to packages that store pages, from now on. */
function announcements(): ArrayObject
{
    /** @var ArrayObject<int, FrontendSurrogateKeysInvalidated> $announced */
    $announced = new ArrayObject;
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use ($announced): void {
        $announced->append($event);
    });

    return $announced;
}

beforeEach(function (): void {
    $this->aliases = Relation::morphMap();
    config([
        'cache.default' => 'array',
        // Every visit gets a copy, as from any real store, and not the very objects another visit worked on.
        'cache.stores.array.serialize' => true,
        'capell.cache_ttl' => 86400,
        'capell-frontend.public_render_data_cache' => true,
        'capell-frontend.write_html_cache' => false,
    ]);
    Cache::forgetDriver('array');
    Cache::flush();
    $this->board = PublicNoticeBoard::install();
    $this->site = noticeSite('notices.test');
    noticesShownBefore();
});

afterEach(function (): void {
    Relation::morphMap($this->aliases, merge: false);
});

it('keeps a stored render while nothing it shows changes', function (): void {
    notice();

    expect(noticeWords())->toBe('Old words')
        ->and(noticeWords())->toBe('Old words')
        ->and($this->board->builds)->toBe(1);
});

it('shows a change to a record on the next visit', function (Closure $change, string $words): void {
    $notice = notice();
    expect(noticeWords())->toBe('Old words')->and(noticeWords())->toBe('Old words');

    $change($notice);

    expect(noticeWords())->toBe($words)
        ->and(noticeWords())->toBe($words)
        ->and($this->board->builds)->toBe(2);
})->with([
    'edited' => [fn (PublicNotice $notice): bool => $notice->update(['words' => 'New words']), 'New words'],
    'unpublished' => [fn (PublicNotice $notice): bool => $notice->update(['visible_until' => now()->subSecond()]), ''],
    'deleted' => [fn (PublicNotice $notice): ?bool => $notice->delete(), ''],
    'deleted for good' => [fn (PublicNotice $notice): ?bool => $notice->forceDelete(), ''],
]);

it('sees every one of several edits made in the same second', function (): void {
    $this->freezeTime();
    $notice = notice();

    foreach (['One', 'Two', 'Three'] as $words) {
        $notice->update(['words' => $words]);
        expect(noticeWords())->toBe($words);
    }
});

it('shows a record again once it is back in public view', function (bool $queriesPublicOnly, Closure $hide, Closure $show): void {
    $this->board->queriesPublicOnly = $queriesPublicOnly;
    $notice = notice();
    $hide($notice);
    expect(noticeWords())->toBe('');

    $show(PublicNotice::query()->withTrashed()->findOrFail($notice->getKey()));

    expect(noticeWords())->toBe('Old words');
})->with([
    'restored' => [
        false,
        fn (PublicNotice $notice): ?bool => $notice->delete(),
        fn (PublicNotice $notice): bool => $notice->restore(),
    ],
    'published' => [
        false,
        fn (PublicNotice $notice): bool => $notice->update(['visible_from' => now()->addDay()]),
        fn (PublicNotice $notice): bool => $notice->update(['visible_from' => now()->subHour()]),
    ],
    'published, when the package never loads a hidden record' => [
        true,
        fn (PublicNotice $notice): bool => $notice->update(['visible_from' => now()->addDay()]),
        fn (PublicNotice $notice): bool => $notice->update(['visible_from' => now()->subHour()]),
    ],
]);

it('stops using a stored render at the moment a record starts or ends', function (array $dates, string $before, string $after): void {
    notice($dates);
    expect(noticeWords())->toBe($before);

    $this->travel(9)->minutes();
    expect(noticeWords())->toBe($before)->and($this->board->builds)->toBe(1);

    $this->travel(1)->minutes();
    expect(noticeWords())->toBe($after)
        ->and(noticeWords())->toBe($after)
        ->and($this->board->builds)->toBe(2);
})->with([
    'end' => [fn (): array => ['visible_until' => now()->addMinutes(10)], 'Old words', ''],
    'start' => [fn (): array => ['visible_from' => now()->addMinutes(10)], '', 'Old words'],
]);

it('waits for the change to be committed', function (): void {
    $notice = notice();
    noticeWords();

    DB::transaction(function () use ($notice): void {
        $builds = $this->board->builds;
        $notice->update(['words' => 'New words']);
        noticeWords();

        // Another connection would still read the old words here: nothing may be cleared yet.
        expect($this->board->builds)->toBe($builds);
    });

    expect(noticeWords())->toBe('New words');
});

it('clears nothing when the change is rolled back', function (): void {
    $notice = notice();
    noticeWords();

    try {
        DB::transaction(function () use ($notice): never {
            $notice->update(['words' => 'New words']);

            throw new RuntimeException('Rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(noticeWords())->toBe('Old words')->and($this->board->builds)->toBe(1);
});

it('never reuses a render that read the old words before the change', function (string $moment): void {
    $notice = notice();
    $this->board->once[$moment] = fn (): bool => $notice->update(['words' => 'New words']);

    // This visit read the old words, and is stored after the change was made.
    expect(noticeWords())->toBe('Old words')
        ->and(noticeWords())->toBe('New words')
        ->and(noticeWords())->toBe('New words')
        ->and($this->board->builds)->toBe(2);
})->with(['changed once read' => 'read', 'changed while built' => 'built']);

it('opens a page while others keep a record it shows busy', function (bool $noted, int $buildsMeanwhile): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $notice = notice();
    $page = Page::query()->where('site_id', $this->site->getKey())->firstOrFail();
    $records = resolve(PublicRenderDataCacheDependencyRegistry::class);
    $noted ? noticeWords() : $records->forget($page);
    $this->board->builds = 0;
    $words = [];
    $waited = 0;

    // A clearing holds the record until everything that shows it is cleared.
    $records->invalidate($page, function () use (&$words, &$waited): void {
        $opened = now();
        $words = [noticeWords(), noticeWords()];
        $waited = $opened->diffInSeconds(now());
    });

    expect($words)->toBe(['Old words', 'Old words'])
        ->and($waited)->toBeLessThanOrEqual(2)
        ->and($this->board->builds)->toBe($buildsMeanwhile);

    // Once the record is free the page is stored again, and renewed when its words change.
    noticeWords();
    $builds = $this->board->builds;
    expect(noticeWords())->toBe('Old words')->and($this->board->builds)->toBe($builds);

    $notice->update(['words' => 'New words']);

    expect(noticeWords())->toBe('New words')->and(noticeWords())->toBe('New words')
        ->and($this->board->builds)->toBe($builds + 1);
})->with([
    'its stored render is noted with the record' => [true, 0],
    'nothing is noted yet, so nothing is stored' => [false, 2],
]);

it('opens a page when the cache store fails to lock a record it shows', function (): void {
    Exceptions::fake();
    // As the file store does when its directory is removed or made by another request at that moment.
    Cache::extend('unlockable', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        #[Override]
        public function lock($name, $seconds = 0, $owner = null)
        {
            throw_if(str_contains($name, 'public-render-dependency'), ErrorException::class, 'Failed to open stream');

            return parent::lock($name, $seconds, $owner);
        }
    }));
    config(['cache.default' => 'unlockable', 'cache.stores.unlockable' => ['driver' => 'unlockable']]);
    noticesShownBefore();
    $notice = notice();

    expect(noticeWords())->toBe('Old words');
    $notice->newQuery()->whereKey($notice->getKey())->update(['words' => 'New words']);

    // Nothing was stored, so even a change that nobody announced shows at once.
    expect(noticeWords())->toBe('New words');
    Exceptions::assertReported(static fn (ErrorException $exception): bool => $exception->getMessage() === 'Failed to open stream');
    // Two visits, and one line in the log: a store that never locks would fill it.
    Exceptions::assertReportedCount(1);
});

it('lets a record it never loads change while the page is built, and builds the page again', function (): void {
    $unseen = notice(['workspace_id' => 1]);
    $this->board->dependsOn = [$unseen];
    $this->board->once['built'] = fn (): bool => $unseen->update(['words' => 'New words']);

    noticeWords();
    noticeWords();
    noticeWords();

    expect($this->board->builds)->toBe(2);
});

it('renews a page that was stored after a clearing took its note away', function (): void {
    $notice = notice();
    $page = Page::query()->where('site_id', $this->site->getKey())->firstOrFail();
    $records = resolve(PublicRenderDataCacheDependencyRegistry::class);
    // A clearing of the page's record ends while the page is being built: nothing is stored yet, and the note goes.
    $this->board->once['built'] = fn () => $records->invalidate($page, static function (): void {});

    expect(noticeWords())->toBe('Old words')
        ->and($records->rulesFor($page))->toBeEmpty();

    // The next visit uses what was stored, and notes it again before it does.
    expect(noticeWords())->toBe('Old words')
        ->and($this->board->builds)->toBe(1)
        ->and($records->rulesFor($page))->not->toBeEmpty();

    $notice->update(['words' => 'New words']);

    expect(noticeWords())->toBe('New words')
        ->and(noticeWords())->toBe('New words')
        ->and($this->board->builds)->toBe(2);
});

it('never shows again a record that was withdrawn while the page was built', function (Closure $withdraw): void {
    $notice = notice();
    $this->board->once['built'] = fn () => $withdraw($notice);

    // This visit read the words before they were withdrawn, and is stored afterwards with no record held.
    expect(noticeWords())->toBe('Old words')
        ->and(noticeWords())->toBe('')
        ->and(noticeWords())->toBe('')
        ->and($this->board->builds)->toBe(2);
})->with([
    'deleted' => [static fn (PublicNotice $notice): mixed => $notice->delete()],
    'deleted for good' => [static fn (PublicNotice $notice): mixed => $notice->forceDelete()],
]);

it('is already up to date when a package clears its stored pages', function (string $event, Closure $change): void {
    $notice = notice();
    noticeWords();
    $seen = null;
    // As the package that stores pages does it: its own listener, registered as it boots.
    Event::listen('eloquent.' . $event . ': *', static function (string $name, array $payload) use (&$seen): void {
        if ($payload[0] instanceof PublicNotice) {
            DB::afterCommit(static function () use (&$seen): void {
                $seen = noticeWords();
            });
        }
    });

    DB::transaction(fn (): mixed => $change($notice));

    expect($seen)->not->toBeNull()->not->toContain('Old words');
})->with([
    'updated' => ['updated', fn (PublicNotice $notice): bool => $notice->update(['words' => 'New words'])],
    'deleted' => ['deleted', fn (PublicNotice $notice): ?bool => $notice->delete()],
]);

it('builds again only the pages that show the record', function (): void {
    $other = noticeSite('other-notices.test');
    $notice = notice(['site_id' => $this->site->getKey()]);
    notice(['site_id' => $other->getKey(), 'words' => 'Other words']);
    noticeWords();
    noticeWords('http://other-notices.test/');
    expect($this->board->builds)->toBe(2);

    $notice->update(['words' => 'New words']);

    expect(noticeWords('http://other-notices.test/'))->toBe('Other words')
        ->and($this->board->builds)->toBe(2)
        ->and(noticeWords())->toBe('New words')
        ->and($this->board->builds)->toBe(3);
});

it('updates every site that shows a shared record', function (): void {
    noticeSite('other-notices.test');
    $notice = notice();
    $urls = ['http://notices.test/', 'http://other-notices.test/'];

    expect(array_map(noticeWords(...), $urls))->toBe(['Old words', 'Old words']);
    $notice->update(['words' => 'New words']);
    expect(array_map(noticeWords(...), $urls))->toBe(['New words', 'New words']);
});

it('sees a change to a record the package served from its own cache', function (string $tracker, bool $whileBuilding): void {
    app()->scoped(RenderedModelTracker::class, $tracker);
    Relation::morphMap(['fixture_notice' => PublicNotice::class]);
    $this->board->keepsNotices = true;
    $notice = notice();
    noticeWords();
    Cache::flush();
    noticeWords();
    $this->board->declaresWhileBuilding = $whileBuilding;
    $this->board->builds = 0;

    // Built again without reading the record from the database, and then stored.
    expect(noticeWords())->toBe('Old words')->and(noticeWords())->toBe('Old words')->and($this->board->builds)->toBe(1);

    $notice->update(['words' => 'New words']);
    $this->board->kept = null;

    expect(noticeWords())->toBe('New words');
})->with([
    'with the default tracker' => CapturingRenderedModelTracker::class,
    'with the tracker of a package that stores pages' => RecordingRenderedModelTracker::class,
])->with(['declared when read' => false, 'declared while the render is built' => true]);

it("stops using a stored render when a record from the package's own cache ends", function (): void {
    $this->board->keepsNotices = true;
    notice(['visible_until' => now()->addMinutes(10)]);
    noticeWords();
    // Not read from the database again, so only the package can say that it is shown.
    Cache::flush();
    noticeWords();
    expect(noticeWords())->toBe('Old words')->and($this->board->kept)->toHaveCount(1);

    $this->travel(11)->minutes();

    expect(noticeWords())->toBe('');
});

it('updates the page in every language', function (): void {
    $french = Language::factory()->createOne(['code' => 'fr']);
    SiteDomain::factory()->site($this->site)->language($french)->create([
        'domain' => 'notices.test', 'scheme' => 'http', 'path' => '/fr', 'default' => false,
    ]);
    $page = Page::query()->where('site_id', $this->site->getKey())->firstOrFail();
    Translation::factory()->for($page, 'translatable')->create(['language_id' => $french->getKey(), 'title' => 'Accueil']);
    PageUrl::factory()->create([
        'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(),
        'site_id' => $this->site->getKey(), 'language_id' => $french->getKey(), 'url' => '/',
    ]);
    $notice = notice();
    $urls = ['http://notices.test/', 'http://notices.test/fr'];
    expect(array_map(noticeWords(...), $urls))->toBe(['Old words', 'Old words'])->and($this->board->builds)->toBe(2);

    $notice->update(['words' => 'New words']);

    expect(array_map(noticeWords(...), $urls))->toBe(['New words', 'New words'])->and($this->board->builds)->toBe(4);
});

it('builds a page again when a record it shows gains a translation', function (): void {
    Relation::morphMap(['fixture_notice' => PublicNotice::class]);
    $notice = notice();
    noticeWords();

    Translation::query()->create([
        'translatable_type' => 'fixture_notice', 'translatable_id' => $notice->getKey(),
        'language_id' => $this->site->language_id, 'title' => 'New words',
    ]);
    noticeWords();

    expect($this->board->builds)->toBe(2);
});

it('leaves live pages stored while a draft is edited', function (bool $watched): void {
    if ($watched) {
        PublicNotice::observe(FrontendCacheInvalidationObserver::class);
    }

    notice();
    $draft = notice(['workspace_id' => 7, 'words' => 'Draft words']);
    noticeWords();
    $announced = [];
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$announced): void {
        $announced[] = $event->surrogateKeys;
    });

    $draft->update(['words' => 'More draft words', 'visible_from' => now()->subHour()]);
    PublicNotice::query()->whereKey($draft->getKey())->firstOrFail()->save();
    $draft->delete();
    $draft->restore();
    // A scheduled clear that takes drafts as well.
    resolve(CacheInvalidationRegistry::class)->invalidateChangedModel(PublicNotice::query()->findOrFail($draft->getKey()));

    expect(noticeWords())->toBe('Old words')
        ->and($this->board->builds)->toBe(1)
        ->and($announced)->toBe([]);
})->with(['a record Core only listens to' => false, 'a record a package has Core clear for' => true]);

it('keeps the pages of other sites stored when a record is saved with nothing changed', function (): void {
    PublicNotice::observe(FrontendCacheInvalidationObserver::class);
    $other = noticeSite('other-notices.test');
    $notice = notice(['site_id' => $this->site->getKey()]);
    notice(['site_id' => $other->getKey(), 'words' => 'Other words']);
    noticeWords();
    noticeWords('http://other-notices.test/');
    $builds = $this->board->builds;
    $announced = announcements();

    PublicNotice::query()->whereKey($notice->getKey())->firstOrFail()->save();
    $page = Page::query()->where('site_id', $this->site->getKey())->firstOrFail();
    $page->save();
    event(new PageSaved(Page::query()->findOrFail($page->getKey())));
    event(new FrontendSurrogateKeysInvalidated(['page-' . $page->getKey()]));

    expect(noticeWords('http://other-notices.test/'))->toBe('Other words')
        ->and($this->board->builds)->toBe($builds)
        ->and($announced)->toHaveCount(1);
});

it('asks for the stored pages of its site to be cleared when a record is restored', function (?bool $ownSite, bool $public): void {
    $other = noticeSite('other-notices.test');
    $notice = notice([
        'site_id' => $ownSite === true ? $this->site->getKey() : null,
        'visible_from' => $public ? now()->subDay() : now()->addDay(),
    ]);
    $notice->delete();

    $announced = [];
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$announced): void {
        array_push($announced, ...$event->surrogateKeys);
    });

    DB::transaction(static function () use ($notice, &$announced): void {
        $notice->restore();
        expect($announced)->toBe([]);
    });

    $sites = $ownSite === true ? [$this->site] : [$this->site, $other];
    expect($announced)->toBe($public ? array_map(static fn (Site $site): string => 'site-' . $site->getKey(), $sites) : []);
})->with([
    'on one site' => [true, true],
    'shared by every site' => [false, true],
    'not public yet' => [true, false],
]);

it('announces the date a package reports, so stored pages showing the record are cleared', function (bool $named): void {
    $notice = notice(['site_id' => $this->site->getKey(), 'visible_until' => now()->addMinute()]);
    noticeWords();
    $this->travel(2)->minutes();
    $announced = [];
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$announced): void {
        $announced[] = [$event->withdrawal?->morphClass, $event->withdrawal?->modelKey, $event->surrogateKeys];
    });

    if ($named) {
        Relation::morphMap(['fixture_notice' => PublicNotice::class]);
    }

    resolve(CacheInvalidationRegistry::class)->invalidateChangedModel(PublicNotice::query()->findOrFail($notice->getKey()));

    expect($announced)->toBe([$named ? ['fixture_notice', $notice->getKey(), []] : [null, null, ['site-' . $this->site->getKey()]]])
        ->and(noticeWords())->toBe('');
})->with(['a record with a morph alias' => true, 'a record without one' => false]);

it('shows new and changed words of a page translation', function (): void {
    $page = Page::query()->where('site_id', $this->site->getKey())->firstOrFail();
    noticeWords();
    $builds = $this->board->builds;

    Translation::query()->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', $page->getKey())->firstOrFail()
        ->update(['title' => 'A new page title']);

    noticeWords();
    expect($this->board->builds)->toBe($builds + 1);
    $this->get('http://notices.test/')->assertSee('A new page title');
});

it('works on every kind of cache store, and from another process', function (string $store): void {
    $directory = useCacheStore($store);

    try {
        noticesShownBefore();
        $notice = notice();
        expect(noticeWords())->toBe('Old words')->and(noticeWords())->toBe('Old words')
            ->and($this->board->builds)->toBe(1);

        // A queue worker or a command has another address, and a manager and connection of its own.
        $address = config('app.url');
        config(['app.url' => 'http://worker.test:8080']);
        app()->forgetInstance(CapellCacheManager::class);
        Cache::forgetDriver($store);
        $notice->update(['words' => 'New words']);
        config(['app.url' => $address]);

        expect(noticeWords())->toBe('New words')->and(noticeWords())->toBe('New words')
            ->and($this->board->builds)->toBe(2);
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['file', 'database']);

it('stores nothing, and still saves the change, while the cache cannot be reached', function (): void {
    $notice = notice();
    Exceptions::fake();
    Cache::extend('unreachable', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        #[Override]
        public function get($key): never
        {
            throw new RuntimeException('The cache cannot be reached');
        }
    }));
    config(['cache.default' => 'unreachable', 'cache.stores.unreachable' => ['driver' => 'unreachable']]);

    expect(resolve(RenderedModelChangeLog::class)->openedAt())->toBeNull()
        ->and(resolve(RenderedModelChangeLog::class)->changedSince(['pages:1'], 1))->toBeTrue()
        ->and($notice->update(['words' => 'New words']))->toBeTrue()
        ->and($notice->refresh()->words)->toBe('New words');

    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'The cache cannot be reached');
});

it('stores nothing that was built while the numbers could not be read', function (): void {
    Exceptions::fake();
    $store = new class extends ArrayStore
    {
        public bool $losesNumbers = false;

        #[Override]
        public function get($key): mixed
        {
            throw_if($this->losesNumbers && str_contains($key, 'rendered-model-change.counter'), RuntimeException::class, 'The numbers cannot be read');

            return parent::get($key);
        }
    };
    Cache::extend('forgetful', fn (): Repository => Cache::repository($store));
    config(['cache.default' => 'forgetful', 'cache.stores.forgetful' => ['driver' => 'forgetful']]);
    noticesShownBefore();
    $notice = notice();
    $store->losesNumbers = true;
    expect(noticeWords())->toBe('Old words');
    $store->losesNumbers = false;

    $notice->update(['words' => 'New words']);

    expect(noticeWords())->toBe('New words');
});

it('costs a record of the application nothing to save', function (string $store): void {
    ApplicationOrder::createTable();
    $directory = useCacheStore($store);

    try {
        noticesShownBefore();
        $order = ApplicationOrder::query()->create(['words' => 'One']);

        expect(costOf(function () use ($order): void {
            $order->update(['words' => 'Two']);
            $order->delete();
            $order->restore();
            $order->forceDelete();
        }))->toBe(['update', 'update', 'update', 'delete']);
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['file', 'database']);

it('writes nothing and takes no lock for a kind of record no page has shown', function (string $store, array $read): void {
    $directory = useCacheStore($store);

    try {
        $notice = notice();

        expect(costOf(fn (): bool => $notice->update(['words' => 'Two'])))->toBe(['update', ...$read])
            ->and(costOf(fn (): ?bool => $notice->delete()))->toBe(['update', ...$read]);
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'file' => ['file', ['RetrievingManyKeys']],
    'database' => ['database', ['RetrievingManyKeys', 'select cache']],
]);

it('shows a change made while the first page ever to show its kind of record is built', function (string $moment): void {
    Cache::flush();
    $notice = notice();
    $this->board->once[$moment] = fn (): bool => $notice->update(['words' => 'New words']);

    // Nothing said yet that a page shows notices, so the change was not written down.
    expect(noticeWords())->toBe('Old words')
        ->and(noticeWords())->toBe('New words')
        ->and(noticeWords())->toBe('New words')
        ->and($this->board->builds)->toBe(2);
})->with(['changed once read' => 'read', 'changed while built' => 'built']);

it('writes a change down for a request that opens while its kind of record is being marked', function (): void {
    $store = new class extends ArrayStore
    {
        public ?Closure $counted = null;

        #[Override]
        public function increment($key, $value = 1): int
        {
            $number = parent::increment($key, $value);
            $counted = $this->counted;
            $this->counted = null;
            $counted instanceof Closure && $counted();

            return $number;
        }
    };
    Cache::extend('watched', fn (): Repository => Cache::repository($store));
    config(['cache.default' => 'watched', 'cache.stores.watched' => ['driver' => 'watched']]);
    $notice = notice();
    $shown = [PublicNotice::TABLE . ':' . $notice->getKey()];
    $log = resolve(RenderedModelChangeLog::class);
    $log->openedAt();

    $openedAt = null;
    $store->counted = static function () use ($log, $notice, &$openedAt): void {
        $openedAt = $log->openedAt();
        $notice->update(['words' => 'New words']);
    };

    $log->markShown($shown);

    expect($openedAt)->toBeInt()->and($log->changedSince($shown, $openedAt))->toBeTrue()
        ->and($log->changedSince($shown, (int) $log->openedAt()))->toBeFalse();
});

it('shows the first record of its kind once it is in public view', function (): void {
    Cache::flush();
    $this->board->queriesPublicOnly = true;
    $notice = notice(['visible_from' => now()->addDay()]);
    expect(noticeWords())->toBe('')->and(noticeWords())->toBe('');

    $notice->update(['visible_from' => now()->subHour()]);

    expect(noticeWords())->toBe('Old words');
});

it('shows a change made after the mark on its kind of record was lost', function (): void {
    $other = noticeSite('other-notices.test');
    $notice = notice(['site_id' => $this->site->getKey()]);
    notice(['site_id' => $other->getKey(), 'words' => 'Other words']);
    noticeWords();
    Cache::forget('capell.cache.rendered-model-change.capell-app.' . hash('xxh128', PublicNotice::TABLE));

    $notice->update(['words' => 'New words']);
    // Another page marks notices again before this one is visited.
    noticeWords('http://other-notices.test/');

    expect(noticeWords())->toBe('New words');
});

it('asks a cache store for no more than a hundred records at once', function (): void {
    $store = new class extends ArrayStore
    {
        public int $most = 0;

        /** @return array<string, mixed> */
        #[Override]
        public function many(array $keys): array
        {
            $this->most = max($this->most, count($keys));

            return parent::many($keys);
        }
    };
    Cache::extend('counting', fn (): Repository => Cache::repository($store));
    config(['cache.default' => 'counting', 'cache.stores.counting' => ['driver' => 'counting']]);
    noticesShownBefore();
    $notices = array_map(static fn (int $number): PublicNotice => notice(['words' => 'Old ' . $number]), range(1, 120));
    noticeWords();

    end($notices)->update(['words' => 'New words']);

    expect(noticeWords())->toContain('New words')->and($store->most)->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
});

it('shows a change to a menu on the next visit', function (Closure $change, string $words): void {
    // As the Navigation package gives every site its menus.
    Site::resolveRelationUsing('navigations', static fn (Site $site): HasMany => $site->hasMany(PublicNotice::class, 'site_id'));
    $this->board->describes = static fn (FrontendContextResolved $resolved): string => 'Menu: ' . $resolved->context->site?->navigations
        ->filter(static fn (PublicNotice $menu): bool => $menu->publishVisibilityState() === PublishVisibilityStateEnum::published)
        ->map(static fn (PublicNotice $menu): string => $menu->words)
        ->implode(', ');
    $menu = notice(['site_id' => $this->site->getKey()]);
    // The site was stored before it had menus.
    Cache::flush();
    noticeWords();
    expect(noticeWords())->toStartWith('Menu: Old words')->and(noticeWords())->toStartWith('Menu: Old words');

    $change($menu);

    expect(noticeWords())->toBe($words)->and(noticeWords())->toBe($words);
})->with([
    'relabelled' => [fn (PublicNotice $menu): bool => $menu->update(['words' => 'New words']), 'Menu: New words | New words'],
    'unpublished' => [fn (PublicNotice $menu): bool => $menu->update(['visible_until' => now()->subSecond()]), 'Menu: '],
    'deleted' => [fn (PublicNotice $menu): ?bool => $menu->delete(), 'Menu: '],
]);

it('clears every stored copy of a menu of the Navigation package when it changes', function (string $event): void {
    $cache = resolve(CapellCacheManager::class);
    resolve(CacheInvalidationRegistry::class);
    $cache->setToCache('navigation-5-site-1-language-1', 'Old menu');
    $cache->setToCache('unrelated', 'Kept');
    $cache->flushLocalCache();
    // The package is not installed here: this is a model of the name it goes by.
    $menu = Mockery::namedMock('Capell\Navigation\Models\Navigation', Model::class, Publishable::class)->makePartial();

    event('eloquent.' . $event . ': ' . $menu::class, [$menu]);
    $cache->flushLocalCache();

    expect($cache->getFromCache('navigation-5-site-1-language-1'))->toBeNull()
        ->and($cache->getFromCache('unrelated'))->toBe('Kept');
})->with(['updated', 'deleted']);

it('shows a change to the theme or the type of a site on the next visit', function (Closure $shown, Closure $record): void {
    $this->board->describes = static fn (FrontendContextResolved $resolved): string => (string) $shown($resolved->context->site, $resolved->context->theme);
    $model = $record($this->site);
    noticeWords();
    expect(noticeWords())->toBe($model->name);

    $model::query()->findOrFail($model->getKey())->update(['name' => 'A new name']);

    expect(noticeWords())->toBe('A new name')->and(noticeWords())->toBe('A new name');
})->with([
    'theme of the page' => [fn (Site $site, ?Theme $theme): ?string => $theme?->name, fn (Site $site): Theme => $site->theme],
    'theme of the site' => [fn (Site $site): ?string => $site->theme?->name, fn (Site $site): Theme => $site->theme],
    'type of the site' => [fn (Site $site): ?string => $site->blueprint?->name, fn (Site $site): Blueprint => $site->blueprint],
]);

it('shows a change after a visit that came before the old copies were cleared', function (): void {
    $language = Language::query()->findOrFail($this->site->language_id);
    $this->board->describes = static fn (FrontendContextResolved $resolved): string => (string) $resolved->context->site?->language?->name;
    noticeWords();
    noticeWords();
    $between = null;
    $cleared = false;
    // The change is recorded by now, but the site is still kept with its old language.
    Event::listen('eloquent.updated: *', static function (string $name, array $payload) use (&$between, &$cleared): void {
        if ($payload[0] instanceof Language) {
            resolve(AfterSave::class)->once('clearing', static function () use (&$cleared): void {
                $cleared = true;
            }, AfterSaveStep::Forget);
            resolve(AfterSave::class)->once('visit', static function () use (&$between, &$cleared): void {
                expect($cleared)->toBeFalse();
                $between = noticeWords();
            }, AfterSaveStep::Mark);
        }
    });

    DB::transaction(static fn (): bool => $language->update(['name' => 'A new name']));

    // The visit in between is answered from the database, and leaves nothing old behind.
    expect($between)->toBe('A new name')
        ->and($cleared)->toBeTrue()
        ->and(noticeWords())->toBe('A new name');
});

it('builds the pages that show a page again when a package has its copies cleared', function (): void {
    $shown = Page::factory()->site($this->site)->published()->withTranslations(languages: $this->site->language, slug: 'shown')->createOne();
    $this->board->describes = static function () use ($shown): string {
        resolve(RenderedModelTracker::class)->track($shown);

        return 'A card';
    };
    noticeWords();
    noticeWords();
    $builds = $this->board->builds;

    resolve(PageCacheInvalidator::class)->onSaved($shown);
    noticeWords();

    expect($this->board->builds)->toBe($builds + 1);
});

it('hears of a change before any package that stores pages', function (Closure $change, string $words): void {
    noticesShownBefore();
    $notice = notice();
    noticeWords();
    expect(noticeWords())->toContain('Old words');
    $shown = [];
    // Stands in for the first thing that Core's own frontend listens to as it boots, and asks for
    // the page the moment it hears. Packages boot later still, and would store what it is given.
    app()->instance(ErrorPageModelInvalidationObserver::class, new class($shown)
    {
        /** @param list<string> $shown */
        public function __construct(private array &$shown) {}

        /** @param array<int, mixed> $arguments */
        public function __call(string $name, array $arguments): void
        {
            if (($arguments[1][0] ?? null) instanceof PublicNotice) {
                $this->shown[] = noticeWords();
            }
        }
    });

    $change($notice);

    expect($shown)->toHaveCount(1)
        ->and($shown[0])->not->toContain('Old words')->toContain($words);
})->with([
    'updated' => [static fn (PublicNotice $notice): bool => $notice->update(['words' => 'New words']), 'New words'],
    'deleted' => [static fn (PublicNotice $notice): ?bool => $notice->delete(), ''],
]);
