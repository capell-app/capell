<?php

declare(strict_types=1);

use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\RenderedModelChangeLog;
use Capell\Frontend\Support\ModelServing\CapturingRenderedModelTracker;
use Capell\Frontend\Tests\Fixtures\PublicNotice;
use Capell\Frontend\Tests\Fixtures\PublicNoticeBoard;
use Capell\Frontend\Tests\Fixtures\RecordingRenderedModelTracker;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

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

beforeEach(function (): void {
    $this->aliases = Relation::morphMap();
    config([
        'cache.default' => 'array',
        'capell.cache_ttl' => 86400,
        'capell-frontend.public_render_data_cache' => true,
        'capell-frontend.write_html_cache' => false,
    ]);
    Cache::flush();
    $this->board = PublicNoticeBoard::install();
    $this->site = noticeSite('notices.test');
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

it('sees a change to a record the package served from its own cache', function (string $tracker): void {
    app()->scoped(RenderedModelTracker::class, $tracker);
    Relation::morphMap(['fixture_notice' => PublicNotice::class]);
    $this->board->keepsNotices = true;
    $notice = notice();
    noticeWords();
    Cache::flush();

    // Built again without reading the record from the database.
    expect(noticeWords())->toBe('Old words')->and($this->board->builds)->toBe(2);

    $notice->update(['words' => 'New words']);
    $this->board->kept = null;

    expect(noticeWords())->toBe('New words');
})->with([
    'with the default tracker' => CapturingRenderedModelTracker::class,
    'with the tracker of a package that stores pages' => RecordingRenderedModelTracker::class,
]);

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

it('leaves live pages stored while a draft is edited', function (): void {
    notice();
    $draft = notice(['workspace_id' => 7, 'words' => 'Draft words']);
    noticeWords();
    $announced = [];
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$announced): void {
        $announced[] = $event->surrogateKeys;
    });

    $draft->update(['words' => 'More draft words', 'visible_from' => now()->subHour()]);
    $draft->delete();
    $draft->restore();

    expect(noticeWords())->toBe('Old words')
        ->and($this->board->builds)->toBe(1)
        ->and($announced)->toBe([]);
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

    try {
        Cache::flush();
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
