<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Actions\Activity\RecordActivityVisitorAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ConsentDecision;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Activity\ActivityClickSubject;
use Capell\Core\Support\Activity\RootZoneTopLevelDomains;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Frontend\Http\Controllers\ActivityBeaconController;
use Capell\Frontend\Support\Http\CrawlerDetector;
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

function makeActivityBeaconControllerForTest(bool $enabled = true, ?ConsentDecisionProvider $consent = null): ActivityBeaconController
{
    $settings = new readonly class($enabled) implements ActivitySettingsReader
    {
        public function __construct(private bool $enabled) {}

        public function collectionEnabled(): bool
        {
            return $this->enabled;
        }

        public function searchCollectionEnabled(): bool
        {
            return false;
        }

        public function retentionDays(): int
        {
            return 1;
        }

        public function visitorRetentionDays(): int
        {
            return 30;
        }
    };

    return new ActivityBeaconController(
        $settings,
        resolve(RecordActivityBucketAction::class),
        resolve(RecordActivityVisitorAction::class),
        new CrawlerDetector,
        $consent ?? resolve(ConsentDecisionProvider::class),
        resolve(ConsentSettings::class),
        resolve(RecordActivitySourceAction::class),
    );
}

it('answers the beacon without a session, and records nothing for a subject it does not know', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    foreach (['page_view', 'search_term'] as $type) {
        $response = $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])
            ->post('http://localhost/_capell/activity', ['type' => $type, 'path' => '/about'])
            ->assertNoContent();

        expect($response->headers->getCookies())->toBe([]);
    }

    // The page view alone was counted: the address is the beacon's own, and not a page of the site.
    expect(resolve(ReservedFrontendPathRegistry::class)->isReserved('_capell/activity'))->toBeTrue()
        ->and(ActivityBucket::query()->pluck('subject_type')->all())->toBe([ActivityBucketSubjectEnum::PageView]);
});

it('records nothing for a crawler or for a page the site does not have', function (string $userAgent, string $path): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    expect(makeActivityBeaconControllerForTest()(Request::create(
        'http://localhost/_capell/activity',
        Symfony\Component\HttpFoundation\Request::METHOD_POST,
        ['type' => 'page_view', 'path' => $path],
        server: ['HTTP_USER_AGENT' => $userAgent],
    ))->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->exists())->toBeFalse()
        ->and(ActivityVisitor::query()->exists())->toBeFalse();
})->with([
    'a crawler on a page' => ['Googlebot/2.1', '/about'],
    'a browser on an unknown page' => ['Mozilla/5.0', '/unknown'],
]);

it('counts no more views from one address than the limit allows, and keeps that address out of the cache', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted', 'capell.analytics.rate_limit_per_minute' => 1]);
    activityBeaconPageForTest();
    $cacheKeys = '';
    Event::listen([KeyWritten::class, RetrievingKey::class], static function (KeyWritten|RetrievingKey $event) use (&$cacheKeys): void {
        $cacheKeys .= $event->key . "\n";
    });
    $view = static fn (string $address): Request => Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, [
        'type' => 'page_view',
        'path' => '/about',
    ], server: ['REMOTE_ADDR' => $address, 'HTTP_USER_AGENT' => 'Mozilla/5.0']);

    makeActivityBeaconControllerForTest()($view('203.0.113.10'));
    makeActivityBeaconControllerForTest()($view('203.0.113.10'));

    expect((int) ActivityBucket::query()->sum('count'))->toBe(1);

    // Another visitor has a limit of their own.
    makeActivityBeaconControllerForTest()($view('203.0.113.11'));

    expect((int) ActivityBucket::query()->sum('count'))->toBe(2)
        ->and($cacheKeys)->not->toBe('')
        ->not->toContain('203.0.113.1');
});

it('honors a page blueprint that disables visit logging', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->createOne();
    $page->blueprint->update(['meta' => ['disable_visit_logs' => true]]);
    PageUrl::factory()->page($page)->language($language)->site($site)->state(['url' => '/about'])->create();

    $request = Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, [
        'type' => 'page_view',
        'path' => '/about',
    ]);

    expect(makeActivityBeaconControllerForTest()($request)->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->count())->toBe(0);
});

it('records one visitor row alongside the page view and none when a gate refuses', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    SiteDomain::factory()->default()->site($site)->language($language)->create();
    $page = Page::factory()->site($site)->createOne();
    PageUrl::factory()->page($page)->language($language)->site($site)->state(['url' => '/about'])->create();

    $payload = ['type' => 'page_view', 'path' => '/about'];
    $server = ['REMOTE_ADDR' => '203.0.113.20', 'HTTP_USER_AGENT' => 'Mozilla/5.0'];
    $request = Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, $payload, server: $server);

    makeActivityBeaconControllerForTest()($request);

    $visitor = ActivityVisitor::query()->sole();

    expect(ActivityVisitor::query()->count())->toBe(1)
        ->and($visitor->site_id)->toBe($site->getKey())
        ->and($visitor->language)->toBe('en')
        ->and($visitor->visitor_hash)->not->toContain('203.0.113.20');

    // Collection disabled and a privacy signal both stop short of the visitor write.
    makeActivityBeaconControllerForTest(false)(Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, $payload, server: $server + ['REMOTE_ADDR' => '203.0.113.21']));
    makeActivityBeaconControllerForTest()(Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, $payload, server: $server + ['REMOTE_ADDR' => '203.0.113.22', 'HTTP_DNT' => '1']));

    expect(ActivityVisitor::query()->count())->toBe(1);
});

function activityBeaconPageForTest(string $domain = 'localhost'): void
{
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    SiteDomain::factory()->default()->site($site)->language($language)->create(['domain' => $domain]);
    $page = Page::factory()->site($site)->createOne();
    PageUrl::factory()->page($page)->language($language)->site($site)->state(['url' => '/about'])->create();
}

function activityBeaconRequestForTest(?string $header = null): Request
{
    $server = ['REMOTE_ADDR' => '203.0.113.30', 'HTTP_USER_AGENT' => 'Mozilla/5.0'] + ($header === null ? [] : [$header => '1']);

    return Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, ['type' => 'page_view', 'path' => '/about'], server: $server);
}

it('counts and identifies visitors according to the analytics decision', function (string $decision, bool $counter, ?string $header, bool $counted, bool $visitor): void {
    config([
        'capell.privacy.consent.defaults.analytics' => $decision,
        'capell.privacy.first_party_counter' => $counter,
    ]);
    activityBeaconPageForTest();

    expect(makeActivityBeaconControllerForTest()(activityBeaconRequestForTest($header))->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->exists())->toBe($counted)
        ->and(ActivityVisitor::query()->exists())->toBe($visitor);
})->with([
    'granted' => ['granted', true, null, true, true],
    'granted without the counter' => ['granted', false, null, true, true],
    'granted with Global Privacy Control' => ['granted', true, 'HTTP_SEC_GPC', false, false],
    'granted with Do Not Track' => ['granted', true, 'HTTP_DNT', false, false],
    'undecided counts without identifying' => ['undecided', true, null, true, false],
    'undecided without the counter' => ['undecided', false, null, false, false],
    'undecided with Global Privacy Control' => ['undecided', true, 'HTTP_SEC_GPC', false, false],
    'denied' => ['denied', true, null, false, false],
]);

it('treats a consent provider that fails as a refusal', function (): void {
    activityBeaconPageForTest();
    $failing = new class implements ConsentDecisionProvider
    {
        public function categories(): array
        {
            return [];
        }

        public function purposes(): array
        {
            return [];
        }

        public function decide(string $purposeOrCategory, Request $request): ConsentDecision
        {
            throw new RuntimeException('Consent store unavailable.');
        }
    };
    $reported = [];
    resolve(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): bool {
        $reported[] = $exception->getMessage();

        return false;
    });

    expect(makeActivityBeaconControllerForTest(consent: $failing)(activityBeaconRequestForTest())->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->exists())->toBeFalse()
        ->and(ActivityVisitor::query()->exists())->toBeFalse()
        ->and($reported)->toBe(['Consent store unavailable.']);
});

it('refuses opt-out signals even when a consent manager grants analytics', function (string $header): void {
    activityBeaconPageForTest();
    $granting = new class implements ConsentDecisionProvider
    {
        public function categories(): array
        {
            return ['essential', 'analytics'];
        }

        public function purposes(): array
        {
            return [];
        }

        public function decide(string $purposeOrCategory, Request $request): ConsentDecision
        {
            return ConsentDecision::Granted;
        }
    };

    expect(makeActivityBeaconControllerForTest(consent: $granting)(activityBeaconRequestForTest($header))->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->exists())->toBeFalse()
        ->and(ActivityVisitor::query()->exists())->toBeFalse();

    expect(makeActivityBeaconControllerForTest(consent: $granting)(activityBeaconRequestForTest())->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->exists())->toBeTrue()
        ->and(ActivityVisitor::query()->exists())->toBeTrue();
})->with(['HTTP_SEC_GPC', 'HTTP_DNT']);

function activityClickRequestForTest(mixed $names, ?string $header = null, string $path = '/about'): Request
{
    $server = ['REMOTE_ADDR' => '203.0.113.40', 'HTTP_USER_AGENT' => 'Mozilla/5.0'] + ($header === null ? [] : [$header => '1']);

    return Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, ['type' => 'click', 'path' => $path, 'names' => $names], server: $server);
}

function activityBeaconServedPageForTest(string $url, ?Site $site = null): void
{
    $site ??= Site::query()->firstOrFail();
    $page = Page::factory()->site($site)->createOne();
    PageUrl::factory()->page($page)->language($site->language)->site($site)->state(['url' => $url])->create();
}

it('counts each click by its page and name, and stores no free text or visitor', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    activityBeaconServedPageForTest('/pricing');
    $pageUrlId = PageUrl::query()->where('url', '/about')->value('id');

    makeActivityBeaconControllerForTest()(activityClickRequestForTest([
        '/pricing',
        '/pricing',
        'external:partner.example.com',
        'track:hero-signup',
        'mailto',
        'button',
        // A crafted request cannot store text, an address, a query or a coordinate.
        'Jane Smith',
        'mailto:jane@example.com',
        '/pricing?plan=pro',
        'external:Partner.Example.com',
        'track:Signed up: jane@example.com',
        ['x' => 10],
        '/' . str_repeat('a', 120),
    ]));

    $counts = ActivityBucket::query()
        ->where('subject_type', 'click')
        ->pluck('count', 'subject_key')
        ->map(fn (mixed $count): int => (int) $count)
        ->all();

    expect($counts)->toEqualCanonicalizing([
        $pageUrlId . ' /pricing' => 2,
        // A host is lowercased, as a browser reports it.
        $pageUrlId . ' external:partner.example.com' => 2,
        $pageUrlId . ' track:hero-signup' => 1,
        $pageUrlId . ' mailto' => 1,
        $pageUrlId . ' button' => 1,
    ])
        ->and(ActivityBucket::query()->where('subject_type', 'page_view')->exists())->toBeFalse()
        ->and(ActivityVisitor::query()->exists())->toBeFalse();
});

it('stores nothing for a click name a genuine beacon could never send', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    makeActivityBeaconControllerForTest()(activityClickRequestForTest([
        'track:Jane Smith 07700 900123',
        'track:Hero-Signup',
        'track:' . str_repeat('a', 65),
        // A label with no letter has the shape of a record ID, not a name for a control.
        'track:42',
        'external:partner.example.com/offer',
        'external:jane@example.com',
        'external:partner.example.com:8080',
        'external:partner example.com',
        'external:-partner.example.com',
        'external:' . str_repeat('a', 64) . '.com',
    ]));

    expect(ActivityBucket::query()->where('subject_type', 'click')->exists())->toBeFalse();
});

it('counts a real host too long to store as an other link, and the rest of its batch', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    $pageUrlId = PageUrl::query()->where('url', '/about')->value('id');
    $longHost = implode('.', array_fill(0, 4, str_repeat('a', 50)));

    makeActivityBeaconControllerForTest()(activityClickRequestForTest(['external:' . $longHost, 'button']));

    expect(ActivityBucket::query()->where('subject_type', 'click')->pluck('count', 'subject_key')->map(fn (mixed $count): int => (int) $count)->all())
        ->toEqualCanonicalizing([
            $pageUrlId . ' link' => 1,
            $pageUrlId . ' button' => 1,
        ]);
});

it('keeps a same-site path only when it is a page the site serves', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    activityBeaconServedPageForTest('/pricing');
    $otherSite = Site::factory()->createOne(['language_id' => Language::query()->value('id')]);
    activityBeaconServedPageForTest('/members', $otherSite);
    $pageUrlId = PageUrl::query()->where('url', '/about')->value('id');

    makeActivityBeaconControllerForTest()(activityClickRequestForTest([
        '/pricing/',
        // A path that is not one of this site's pages can carry a token or a person's name.
        '/password/reset/abc123token',
        '/users/jane-smith',
        '/members',
    ]));

    expect(ActivityBucket::query()->where('subject_type', 'click')->pluck('count', 'subject_key')->map(fn (mixed $count): int => (int) $count)->all())
        ->toEqualCanonicalizing([
            $pageUrlId . ' /pricing' => 1,
            $pageUrlId . ' link' => 3,
        ]);
});

it('counts a page view for an address however the browser spells its percent-encoding', function (string $stored, string $sent): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    activityBeaconServedPageForTest($stored);
    $pageUrlId = PageUrl::query()->where('url', $stored)->value('id');

    $request = Request::create('http://localhost/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, ['type' => 'page_view', 'path' => $sent], server: ['REMOTE_ADDR' => '203.0.113.50', 'HTTP_USER_AGENT' => 'Mozilla/5.0']);

    makeActivityBeaconControllerForTest()($request);

    expect(ActivityBucket::query()->where('subject_type', 'page_view')->pluck('count', 'subject_key')->map(fn (mixed $count): int => (int) $count)->all())
        ->toBe([(string) $pageUrlId => 1]);
})->with([
    'upper-case hex, as a browser sends it' => ['/caf%C3%A9', '/caf%C3%A9'],
    'lower-case hex' => ['/caf%C3%A9', '/caf%c3%a9'],
    'unencoded characters' => ['/caf%C3%A9', '/café'],
    'an encoded character stored literally' => ['/EV%20Show%20Plates:%20Display-Only', '/EV%20Show%20Plates%3A%20Display-Only'],
    'a trailing slash' => ['/caf%C3%A9', '/caf%C3%A9/'],
]);

it('keeps a click destination whose address is percent-encoded, stored in the page address spelling', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    activityBeaconServedPageForTest('/caf%C3%A9');
    activityBeaconServedPageForTest('/EV%20Show%20Plates:%20Display-Only');
    $pageUrlId = PageUrl::query()->where('url', '/about')->value('id');

    makeActivityBeaconControllerForTest()(activityClickRequestForTest([
        '/caf%c3%a9/',
        '/EV%20Show%20Plates%3A%20Display-Only',
        // Not a page of this site, whatever its spelling.
        '/caf%C3%A9-unknown',
    ]));

    expect(ActivityBucket::query()->where('subject_type', 'click')->pluck('count', 'subject_key')->map(fn (mixed $count): int => (int) $count)->all())
        ->toEqualCanonicalizing([
            $pageUrlId . ' /caf%C3%A9' => 1,
            $pageUrlId . ' /EV%20Show%20Plates:%20Display-Only' => 1,
            $pageUrlId . ' link' => 1,
        ]);
});

it('counts a click from a page whose own address is percent-encoded', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    activityBeaconServedPageForTest('/caf%C3%A9');
    $pageUrlId = PageUrl::query()->where('url', '/caf%C3%A9')->value('id');

    makeActivityBeaconControllerForTest()(activityClickRequestForTest(['button'], path: '/caf%c3%a9'));

    expect(ActivityBucket::query()->where('subject_type', 'click')->pluck('count', 'subject_key')->map(fn (mixed $count): int => (int) $count)->all())
        ->toBe([$pageUrlId . ' button' => 1]);
});

it('stops adding new click names to a page once its bucket holds the most it may', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    $site = Site::query()->firstOrFail();
    $pageUrlId = (int) PageUrl::query()->where('url', '/about')->value('id');
    $record = resolve(RecordActivityBucketAction::class);

    for ($name = 1; $name <= ActivityClickSubject::MAX_NAMES_PER_PAGE_BUCKET; $name++) {
        $record->execute($site, 'en', ActivityBucketSubjectEnum::Click, ActivityClickSubject::key($pageUrlId, 'track:seen-' . $name));
    }

    // A forged beacon cannot keep inventing names, but a name already counted still counts.
    makeActivityBeaconControllerForTest()(activityClickRequestForTest(['track:invented', 'track:seen-1']));

    $click = ActivityBucket::query()->where('subject_type', 'click');

    expect((clone $click)->count())->toBe(ActivityClickSubject::MAX_NAMES_PER_PAGE_BUCKET)
        ->and((clone $click)->where('subject_key', 'like', '% track:invented')->exists())->toBeFalse()
        ->and((int) (clone $click)->where('subject_key', ActivityClickSubject::key($pageUrlId, 'track:seen-1'))->value('count'))->toBe(2);
});

it('refuses a click batch over the limit, or one for a page Capell does not serve', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    makeActivityBeaconControllerForTest()(activityClickRequestForTest(array_fill(0, 21, 'button')));
    makeActivityBeaconControllerForTest()(activityClickRequestForTest(['button'], path: '/unknown'));
    makeActivityBeaconControllerForTest()(activityClickRequestForTest('button'));

    expect(ActivityBucket::query()->exists())->toBeFalse();

    makeActivityBeaconControllerForTest()(activityClickRequestForTest(array_fill(0, 20, 'button')));

    expect((int) ActivityBucket::query()->where('subject_type', 'click')->sum('count'))->toBe(20);
});

it('counts clicks under the same consent rules as page views', function (string $decision, bool $counter, ?string $header, bool $counted): void {
    config([
        'capell.privacy.consent.defaults.analytics' => $decision,
        'capell.privacy.first_party_counter' => $counter,
    ]);
    activityBeaconPageForTest();

    expect(makeActivityBeaconControllerForTest()(activityClickRequestForTest(['button'], $header))->getStatusCode())->toBe(204)
        ->and(ActivityBucket::query()->where('subject_type', 'click')->exists())->toBe($counted)
        ->and(ActivityVisitor::query()->exists())->toBeFalse();
})->with([
    'granted' => ['granted', false, null, true],
    'granted with Global Privacy Control' => ['granted', true, 'HTTP_SEC_GPC', false],
    'undecided under the counter' => ['undecided', true, null, true],
    'undecided without the counter' => ['undecided', false, null, false],
    'denied' => ['denied', true, null, false],
]);

function activitySourceRequestForTest(array $source, ?string $header = null, string $type = 'page_view', string $host = 'localhost'): Request
{
    $server = ['REMOTE_ADDR' => '203.0.113.50', 'HTTP_USER_AGENT' => 'Mozilla/5.0'] + ($header === null ? [] : [$header => '1']);
    $payload = ['type' => $type, 'path' => '/about', 'source' => $source] + ($type === 'click' ? ['names' => ['button']] : []);

    return Request::create('http://' . $host . '/_capell/activity', Symfony\Component\HttpFoundation\Request::METHOD_POST, $payload, server: $server);
}

/** @return array<string, int> */
function activitySourceCountsForTest(): array
{
    return ActivitySourceDay::query()
        ->orderBy('source_key')
        ->get()
        ->mapWithKeys(fn (ActivitySourceDay $day): array => [$day->source_type->value . ' ' . $day->source_key => $day->count])
        ->all();
}

it('counts where a visit arrived from alongside its page view, as a hostname and campaign only', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    $source = [
        'referrer' => 'News.Example.com',
        'utm_source' => 'Newsletter',
        'utm_medium' => 'email',
        'utm_campaign' => 'Autumn   Sale',
    ];

    makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
    makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));

    $day = ActivitySourceDay::query()->firstOrFail();

    expect(activitySourceCountsForTest())->toBe([
        'referrer news.example.com' => 2,
        'campaign newsletter|email|autumn sale' => 2,
    ])
        ->and($day->site_id)->toBe(Site::query()->value('id'))
        ->and($day->language)->toBe('en')
        ->and($day->day->toDateString())->toBe(now('UTC')->toDateString());
});

it('counts a source posted to the activity route as the beacon sends it', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    $this->withHeaders(['User-Agent' => 'Mozilla/5.0'])
        ->postJson('http://localhost/_capell/activity', [
            'type' => 'page_view',
            'path' => '/about',
            'source' => ['referrer' => 'news.example.com', 'utm_source' => 'Newsletter', 'utm_medium' => 'email'],
        ])
        ->assertNoContent();

    expect(activitySourceCountsForTest())->toBe([
        'referrer news.example.com' => 1,
        'campaign newsletter|email|' => 1,
    ]);
});

it('reports a broken root zone list once and still counts the page view, its campaign and the visitor', function (string $contents): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    Exceptions::fake();
    $list = tempnam(sys_get_temp_dir(), 'capell-tlds-');
    file_put_contents($list, $contents);
    app()->instance(RootZoneTopLevelDomains::class, new RootZoneTopLevelDomains($list));
    $source = ['referrer' => 'news.example.com', 'utm_source' => 'newsletter'];

    try {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
    } finally {
        unlink($list);
    }

    Exceptions::assertReportedCount(1);
    expect(ActivityBucket::query()->where('subject_type', ActivityBucketSubjectEnum::PageView)->sum('count'))->toEqual(2)
        ->and(ActivityVisitor::query()->exists())->toBeTrue()
        ->and(activitySourceCountsForTest())->toBe(['campaign newsletter||' => 2]);
})->with([
    'it throws' => ['<?php throw new RuntimeException("Broken list");'],
    'it is not a list of names' => ['<?php return ["com" => true];'],
    'it is empty' => ['<?php return [];'],
]);

it('reports a broken root zone list once an hour, not on every PHP-FPM request', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    Exceptions::fake();
    $list = tempnam(sys_get_temp_dir(), 'capell-tlds-');
    file_put_contents($list, '<?php throw new RuntimeException("Broken list");');
    app()->instance(RootZoneTopLevelDomains::class, new RootZoneTopLevelDomains($list));
    $source = ['referrer' => 'news.example.com'];

    try {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
        startFreshPhpRequestForTest();
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));

        Exceptions::assertReportedCount(1);

        $this->travel(RootZoneTopLevelDomains::RETRY_SECONDS + 1)->seconds();
        startFreshPhpRequestForTest();
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
    } finally {
        unlink($list);
    }

    Exceptions::assertReportedCount(2);
    expect(ActivityBucket::query()->where('subject_type', ActivityBucketSubjectEnum::PageView)->sum('count'))->toEqual(3)
        ->and(activitySourceCountsForTest())->toBe([]);
});

it('reports a broken root zone list and still counts the page view while the cache is down', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    Exceptions::fake();
    // A cache store that is down for this class's report key only, so nothing else on the
    // request path is affected.
    Cache::extend('root-zone-outage', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        public function add(string $key, mixed $value, int $seconds): bool
        {
            throw_if(str_starts_with($key, 'capell:root-zone-tlds:'), RuntimeException::class, 'Cache is down');

            if ($this->get($key) !== null) {
                return false;
            }

            return $this->put($key, $value, $seconds);
        }
    }));
    config(['cache.stores.root-zone-outage' => ['driver' => 'root-zone-outage'], 'cache.default' => 'root-zone-outage']);
    $list = tempnam(sys_get_temp_dir(), 'capell-tlds-');
    file_put_contents($list, '<?php throw new RuntimeException("Broken list");');
    app()->instance(RootZoneTopLevelDomains::class, new RootZoneTopLevelDomains($list));

    try {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest(['referrer' => 'news.example.com', 'utm_source' => 'newsletter']));
    } finally {
        unlink($list);
    }

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Broken list');
    expect(ActivityBucket::query()->where('subject_type', ActivityBucketSubjectEnum::PageView)->sum('count'))->toEqual(1)
        ->and(activitySourceCountsForTest())->toBe(['campaign newsletter||' => 1]);
});

it('picks up a repaired root zone list in a long-lived process after the retry interval', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();
    Exceptions::fake();
    $list = tempnam(sys_get_temp_dir(), 'capell-tlds-');
    file_put_contents($list, '<?php return [];');
    app()->instance(RootZoneTopLevelDomains::class, new RootZoneTopLevelDomains($list));
    $source = ['referrer' => 'news.example.com'];

    try {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
        file_put_contents($list, "<?php return ['com'];");
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));

        expect(activitySourceCountsForTest())->toBe([]);

        $this->travel(RootZoneTopLevelDomains::RETRY_SECONDS + 1)->seconds();
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
    } finally {
        unlink($list);
    }

    Exceptions::assertReportedCount(1);
    expect(activitySourceCountsForTest())->toBe(['referrer news.example.com' => 1]);
});

// A test that breaks a list must not leave it broken for the tests after it.
afterEach(function (): void {
    startFreshPhpRequestForTest();
});

/** PHP-FPM starts every request with empty statics; reset the lists read in this process. */
function startFreshPhpRequestForTest(): void
{
    foreach (['loaded', 'brokenUntil'] as $property) {
        new ReflectionProperty(RootZoneTopLevelDomains::class, $property)->setValue(null, []);
    }
}

it('does not count the site itself as where a visit came from', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest('example.org');
    $site = Site::query()->firstOrFail();
    SiteDomain::factory()->site($site)->language($site->language)->create(['domain' => 'shop.example.com']);

    foreach (['example.org', 'www.example.org', 'EXAMPLE.ORG', 'shop.example.com', 'www.shop.example.com'] as $referrer) {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest(['referrer' => $referrer], host: 'example.org'));
    }

    makeActivityBeaconControllerForTest()(activitySourceRequestForTest(['referrer' => 'partner.example.com'], host: 'example.org'));

    expect(activitySourceCountsForTest())->toBe(['referrer partner.example.com' => 1]);
});

it('stores no source value the source rules drop or that a genuine beacon could not send', function (): void {
    config(['capell.privacy.consent.defaults.analytics' => 'granted']);
    activityBeaconPageForTest();

    foreach ([
        ['referrer' => 'news.example.com/story?id=12345'],
        ['referrer' => '192.168.1.20'],
        ['referrer' => 'janes-macbook'],
        ['referrer' => 'jane-laptop.local'],
        ['referrer' => 'wiki.corp'],
        ['referrer' => '10.0.0.5.nip.io'],
        ['referrer' => 'jane@example.com'],
        ['referrer' => 'news.example.com:8080'],
        ['referrer' => ['news.example.com']],
        ['utm_source' => 'jane.smith@example.com', 'utm_campaign' => 'autumn'],
        ['utm_source' => 'https://example.com/?ref=jane'],
        ['utm_source' => '+44 7700 900123'],
        ['utm_source' => 'order 12345'],
        ['utm_source' => 'a1b2c3d4e5f6g7h8i9j0'],
        ['utm_source' => str_repeat('a', 61)],
        ['utm_source' => 'news<script>'],
        ['utm_medium' => 'email', 'utm_campaign' => 'autumn'],
    ] as $source) {
        makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source));
    }

    // A usable source keeps its campaign while a dropped part is recorded as empty.
    makeActivityBeaconControllerForTest()(activitySourceRequestForTest([
        'utm_source' => 'newsletter',
        'utm_medium' => 'jane@example.com',
        'utm_campaign' => 'customer 1234567',
    ]));

    expect(activitySourceCountsForTest())->toBe(['campaign newsletter||' => 1]);
});

it('counts where a visit came from under the same consent rules as its page view, and never for a click', function (string $decision, bool $counter, ?string $header, bool $counted): void {
    config([
        'capell.privacy.consent.defaults.analytics' => $decision,
        'capell.privacy.first_party_counter' => $counter,
    ]);
    activityBeaconPageForTest();
    $source = ['referrer' => 'news.example.com', 'utm_source' => 'newsletter'];

    makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source, $header));
    makeActivityBeaconControllerForTest()(activitySourceRequestForTest($source, $header, 'click'));

    expect(ActivitySourceDay::query()->sum('count'))->toEqual($counted ? 2 : 0)
        ->and(ActivitySourceDay::query()->count())->toBe($counted ? 2 : 0);
})->with([
    'granted' => ['granted', false, null, true],
    'granted with Global Privacy Control' => ['granted', true, 'HTTP_SEC_GPC', false],
    'granted with Do Not Track' => ['granted', true, 'HTTP_DNT', false],
    'undecided under the counter' => ['undecided', true, null, true],
    'undecided without the counter' => ['undecided', false, null, false],
    'denied' => ['denied', true, null, false],
]);
