<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ConsentDecision;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Frontend\Settings\FrontendSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
        'capell.analytics.collection_enabled' => true,
        'capell.analytics.rate_limit_per_minute' => 1000,
    ]);
    RateLimiter::clear('capell-activity-not-found:' . hash_hmac('sha256', '127.0.0.1', (string) config('app.key')));
});

/**
 * @return array{Site, SiteDomain, Page}
 */
function notFoundActivitySite(): array
{
    $english = Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english], siteDomainData: [
        'domain' => 'notfound.example.test', 'scheme' => 'http', 'port' => 8125, 'path' => null,
    ])->createOne();
    $page = Page::factory()->site($site)->withTranslations([$english])->published()->createOne([
        'content_structure_override' => ContentStructure::Html->value,
    ]);
    $translation = $page->translations()->where('language_id', $english->getKey())->sole();
    $meta = is_array($translation->meta) ? $translation->meta : [];
    $translation->update(['title' => 'About', 'content' => '<p>About body</p>', 'meta' => array_replace($meta, ['slug' => 'about'])]);

    return [$site, $site->siteDomains()->sole(), $page];
}

/** An address the site once published and no longer serves: a disabled page URL. */
function notFoundFormerAddress(Site $site, Page $page, string $url): PageUrl
{
    return PageUrl::factory()->site($site)->language($site->language)->page($page)->createOne([
        'url' => $url,
        'status' => false,
    ]);
}

/** @return array<string, int> */
function notFoundBuckets(Site $site): array
{
    return ActivityBucket::query()
        ->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->get(['subject_key', 'count'])
        ->groupBy('subject_key')
        ->map(static fn (Collection $buckets): int => (int) $buckets->sum('count'))
        ->all();
}

/** Exercise both equality rules on each engine used by the feature-test matrix. */
function notFoundAddressCollation(bool $caseSensitive = false): void
{
    $collation = DB::connection()->getDriverName() === 'sqlite'
        ? ($caseSensitive ? 'BINARY' : 'NOCASE')
        : ($caseSensitive ? 'utf8mb4_bin' : 'utf8mb4_unicode_ci');
    foreach ([[new PageUrl, 'url'], [new ActivityBucket, 'subject_key'], [new ActivitySubjectDay, 'subject_key']] as [$model, $column]) {
        Schema::table($model->getTable(), function (Blueprint $table) use ($column, $collation): void {
            $table->string($column, 191)->collation($collation)->change();
        });
    }
}

function notFoundConsentProvider(ConsentDecision $decision): ConsentDecisionProvider
{
    return new readonly class($decision) implements ConsentDecisionProvider
    {
        public function __construct(private ConsentDecision $decision) {}

        #[Override]
        public function categories(): array
        {
            return [];
        }

        #[Override]
        public function purposes(): array
        {
            return [];
        }

        #[Override]
        public function decide(string $purposeOrCategory, Request $request): ConsentDecision
        {
            return $this->decision;
        }
    };
}

it('counts a not-found address the site once published under that address and reads it back', function (): void {
    [$site, $domain, $page] = notFoundActivitySite();
    notFoundFormerAddress($site, $page, '/old-pricing');
    notFoundFormerAddress($site, $page, '/features/page-layouts');

    $this->get($domain->full_url . '/old-pricing?utm_source=mail')->assertNotFound();
    $this->get($domain->full_url . '/old-pricing/')->assertNotFound();
    $this->get($domain->full_url . '/features/page-layouts')->assertNotFound();
    $this->get($domain->full_url . '/never-published')->assertNotFound();
    $this->get($domain->full_url . '/about')->assertOk();

    expect(notFoundBuckets($site))->toEqualCanonicalizing(['/old-pricing' => 2, '/features/page-layouts' => 1, ActivitySource::OTHER => 1]);

    $today = CarbonImmutable::now('UTC');
    $paths = resolve(ReadActivityRangeAction::class)->notFoundPaths([(int) $site->getKey()], null, $today, $today, 10);
    $range = resolve(ReadActivityRangeAction::class)->execute([(int) $site->getKey()], null, $today, $today, 10);

    expect($paths)->toBe(['total' => 4, 'paths' => [['path' => '/old-pricing', 'count' => 2], ['path' => '/features/page-layouts', 'count' => 1]]])
        ->and($range->notFound)->toBe(4)
        ->and($range->topNotFoundPaths)->toBe($paths['paths'])
        ->and($range->pageViews)->toBe(0);
});

it('does not lose or misattribute a mounted-domain not-found request to a nested address', function (bool $nestedAddress): void {
    [$site, $domain, $page] = notFoundActivitySite();
    $domain->update(['path' => '/showcase']);
    notFoundFormerAddress($site, $page, '/old-pricing');

    if ($nestedAddress) {
        notFoundFormerAddress($site, $page, '/showcase/old-pricing');
    }

    $this->get($domain->full_url . '/old-pricing?source=mail')->assertNotFound();

    expect(notFoundBuckets($site))->toBe(['/old-pricing' => 1]);
})->with(['without a nested address' => false, 'with a competing nested address' => true]);

it('never stores a path the site did not publish, however ordinary it looks, but keeps it in the total', function (string $path): void {
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . $path)->assertNotFound();

    $today = CarbonImmutable::now('UTC');

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 1])
        ->and(resolve(ReadActivityRangeAction::class)->notFoundPaths([(int) $site->getKey()], null, $today, $today, 10))
        ->toBe(['total' => 1, 'paths' => []]);
})->with([
    'a name in a slug' => '/patients/jane-smith',
    'a hex token in a slug' => '/reset/deadbeefcafebabe',
    'an ordinary slug' => '/old-pricing',
    'a long number' => '/orders/12345678',
    'a token with digits' => '/password/reset/a8f3k2l9q0w8e7r6t5y4u3',
    'a long lowercase token' => '/password/reset/abcdefghijklmnopqrstuvwx',
    'an ip address' => '/hosts/10.0.0.1',
    'a mixed-case token' => '/invitations/CqUafhJmZaHkWpVrXeNtLyBs',
    'a formatted phone number' => '/phones/07700-900-123',
    'a hyphenated date' => '/dob/1990-01-01',
    'a date as segments' => '/dob/1990/01/01',
    'an underscored date' => '/dob/01_01_1990',
]);

it('does not store an address another site published', function (): void {
    [$site, $domain] = notFoundActivitySite();
    $other = Site::factory()->createOne();
    PageUrl::factory()->site($other)->createOne(['url' => '/their-page', 'status' => false]);

    $this->get($domain->full_url . '/their-page')->assertNotFound();

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 1]);
});

it('counts a path longer than an address can be once, as other, without looking it up', function (): void {
    [$site, $domain] = notFoundActivitySite();
    // Eight plain slug segments, 208 characters: every part looks ordinary, the whole is too long.
    $path = str_repeat('/abcdefghijklmnopqrst-abcd', 8);
    expect(strlen($path))->toBeGreaterThan(ActivityNotFoundSubject::MAX_PATH_LENGTH);

    $this->get($domain->full_url . $path)->assertNotFound();

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 1]);
});

it('stores a published address of exactly the longest length and sends one character more to other', function (): void {
    [$site, , $page] = notFoundActivitySite();
    $language = (string) $site->language?->code;
    $longest = '/' . str_repeat('a', ActivityNotFoundSubject::MAX_PATH_LENGTH - 1);
    notFoundFormerAddress($site, $page, $longest);

    expect(resolve(RecordNotFoundActivityAction::class)->execute($site, $language, $longest))->toBe($longest)
        ->and(resolve(RecordNotFoundActivityAction::class)->execute($site, $language, $longest . 'a'))->toBe(ActivitySource::OTHER)
        ->and(notFoundBuckets($site))->toEqualCanonicalizing([$longest => 1, ActivitySource::OTHER => 1]);
});

it('adds a single other row however many invented paths a flood requests', function (): void {
    $this->freezeTime();
    [$site, $domain] = notFoundActivitySite();

    for ($i = 0; $i < 120; $i++) {
        $this->get($domain->full_url . '/flood-' . $i)->assertNotFound();
    }

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 120]);
});

it('counts every not-found request per subject across a bucket boundary', function (): void {
    $beforeBoundary = CarbonImmutable::parse('2026-11-20 10:04:59', 'UTC');
    $this->travelTo($beforeBoundary);
    [$site, $domain, $page] = notFoundActivitySite();
    notFoundFormerAddress($site, $page, '/old-pricing');

    for ($i = 0; $i < 5; $i++) {
        if ($i === 2) {
            $this->travelTo($beforeBoundary->addSecond());
        }

        $this->get($domain->full_url . '/flood-' . $i)->assertNotFound();
        $this->get($domain->full_url . '/old-pricing')->assertNotFound();
    }

    $buckets = ActivityBucket::query()
        ->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->get();

    expect($buckets)->toHaveCount(4)
        ->and($buckets->pluck('bucket_started_at')->map(static fn (CarbonImmutable $start): string => $start->toDateTimeString())->unique()->values()->all())
        ->toEqualCanonicalizing(['2026-11-20 10:00:00', '2026-11-20 10:05:00'])
        ->and(notFoundBuckets($site))->toEqualCanonicalizing([ActivitySource::OTHER => 5, '/old-pricing' => 5]);
});

it('counts a not-found answer exactly once when custom error pages are off', function (): void {
    $settings = resolve(FrontendSettings::class);
    $settings->custom_error_page_enabled = false;
    $settings->save();
    [$site, $domain, $page] = notFoundActivitySite();
    notFoundFormerAddress($site, $page, '/old-pricing');

    $this->get($domain->full_url . '/old-pricing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe(['/old-pricing' => 1]);
});

it('counts nothing for a crawler or a visitor who opted out', function (array $headers): void {
    [$site, $domain] = notFoundActivitySite();

    $this->withHeaders($headers)->get($domain->full_url . '/missing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe([]);
})->with([
    'crawler' => [['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']],
    'do not track' => [['DNT' => '1']],
    'global privacy control' => [['Sec-GPC' => '1']],
]);

it('stops counting once the visitor has used up the rate limit', function (): void {
    config(['capell.analytics.rate_limit_per_minute' => 2]);
    [$site, $domain] = notFoundActivitySite();

    for ($i = 0; $i < 4; $i++) {
        $this->get($domain->full_url . '/missing')->assertNotFound();
    }

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 2]);
});

it('counts nothing while activity collection is off', function (): void {
    config(['capell.analytics.collection_enabled' => false]);
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . '/missing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe([]);
});

it('counts nothing for an undecided visitor when the first-party counter is off', function (): void {
    config(['capell.privacy.first_party_counter' => false]);
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . '/missing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe([]);
});

it('counts nothing for a visitor who refused analytics', function (): void {
    app()->instance(ConsentDecisionProvider::class, notFoundConsentProvider(ConsentDecision::Denied));
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . '/missing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe([]);
});

it('lets a browser opt-out signal win over a provider that grants analytics', function (array $headers, array $expected): void {
    app()->instance(ConsentDecisionProvider::class, notFoundConsentProvider(ConsentDecision::Granted));
    [$site, $domain] = notFoundActivitySite();

    $this->withHeaders($headers)->get($domain->full_url . '/missing')->assertNotFound();

    expect(notFoundBuckets($site))->toBe($expected);
})->with([
    'granted, no signal' => [[], [ActivitySource::OTHER => 1]],
    'granted with do not track' => [['DNT' => '1'], []],
    'granted with global privacy control' => [['Sec-GPC' => '1'], []],
]);

it('rolls a day of not-found addresses up and reads them from the rollup once the raw buckets are gone', function (): void {
    [$site, $domain, $page] = notFoundActivitySite();
    notFoundFormerAddress($site, $page, '/old-pricing');
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');

    $this->travelTo($day);
    $this->get($domain->full_url . '/old-pricing')->assertNotFound();
    $this->get($domain->full_url . '/old-pricing')->assertNotFound();

    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
    ActivityBucket::query()->where('subject_type', ActivityBucketSubjectEnum::NotFound)->delete();

    expect(ActivitySubjectDay::query()
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
        ->pluck('count', 'subject_key')
        ->map(static fn (mixed $count): int => (int) $count)
        ->all())->toBe(['/old-pricing' => 2])
        ->and(resolve(ReadActivityRangeAction::class)->notFoundPaths([(int) $site->getKey()], null, $day, $day, 10))
        ->toBe(['total' => 2, 'paths' => [['path' => '/old-pricing', 'count' => 2]]]);
});

it('combines a completed rollup with raw requests after a stored address changes case', function (bool $removeAddress): void {
    notFoundAddressCollation();
    [$site, $domain, $page] = notFoundActivitySite();
    $address = notFoundFormerAddress($site, $page, '/Old-Contact');
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $this->get($domain->full_url . '/Old-Contact')->assertNotFound();

    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    $address->update(['url' => '/old-contact']);
    $this->get($domain->full_url . '/old-contact')->assertNotFound();

    $reader = resolve(ReadActivityRangeAction::class);
    $siteIds = [(int) $site->getKey()];
    $combined = ['total' => 2, 'paths' => [['path' => '/old-contact', 'count' => 2]]];
    expect($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 10))->toBe($combined)
        ->and($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1))->toBe($combined);

    if ($removeAddress) {
        $address->forceDelete();
    } else {
        // The current spelling wins even without a request under that spelling yet.
        $address->update(['url' => '/OLD-CONTACT']);
    }

    $path = $removeAddress ? '/Old-Contact' : '/OLD-CONTACT';
    $expected = ['total' => 2, 'paths' => [['path' => $path, 'count' => 2]]];
    expect($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 10))->toBe($expected)
        ->and($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1))->toBe($expected)
        ->and($reader->execute($siteIds, null, $day, $day->addDay(), 1)->topNotFoundPaths)->toBe($expected['paths']);

    $this->travelTo($day->addDays(2));
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-21');
    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    expect($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1))->toBe($expected);
})->with(['current stored spelling' => false, 'SQL minimum spelling after removal' => true]);

it('merges case-edited raw buckets before the daily rollup chooses its rows', function (): void {
    notFoundAddressCollation();
    [$site, $domain, $page] = notFoundActivitySite();
    $address = notFoundFormerAddress($site, $page, '/Old-Contact');
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $this->get($domain->full_url . '/Old-Contact')->assertNotFound();
    $this->travelTo($day->addMinutes(5));
    $address->update(['url' => '/old-contact']);
    $this->get($domain->full_url . '/old-contact')->assertNotFound();
    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');

    expect(ActivitySubjectDay::query()->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)->get()
        ->map(static fn (ActivitySubjectDay $row): array => [$row->subject_key, $row->count])->all())
        ->toBe([['/old-contact', 2]]);
});

it('keeps case-sensitive not-found addresses separate in both readers and rollup', function (): void {
    notFoundAddressCollation(caseSensitive: true);
    [$site, , $page] = notFoundActivitySite();
    notFoundFormerAddress($site, $page, '/A');
    notFoundFormerAddress($site, $page, '/a');
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $record = resolve(RecordNotFoundActivityAction::class);
    $record->execute($site, 'en', '/A');
    $record->execute($site, 'en', '/a');
    $record->execute($site, 'en', '/a');

    $reader = resolve(ReadActivityRangeAction::class);
    $siteIds = [(int) $site->getKey()];
    $expected = ['total' => 3, 'paths' => [['path' => '/a', 'count' => 2], ['path' => '/A', 'count' => 1]]];
    expect($reader->notFoundPaths($siteIds, null, $day, $day, 10))->toBe($expected)
        ->and($reader->execute($siteIds, null, $day, $day, 10)->topNotFoundPaths)->toBe($expected['paths']);

    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
    expect(ActivitySubjectDay::query()->where('site_id', $site->getKey())->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->orderBy('subject_key')->pluck('count', 'subject_key')->all())->toBe(['/A' => 1, '/a' => 2]);
    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    expect($reader->notFoundPaths($siteIds, null, $day, $day, 10))->toBe($expected);
});

it('reads and rolls up not-found activity with a Laravel connection table prefix', function (bool $rollupFirst): void {
    // Rename this test's isolated tables before enabling Laravel's physical prefix.
    $schema = DB::connection()->getDriverName() === 'sqlite' ? 'main' : DB::connection()->getDatabaseName();
    $tables = Schema::getTableListing(schema: $schema, schemaQualified: false);
    foreach ($tables as $table) {
        Schema::rename($table, 'dbp_' . $table);
    }

    DB::connection()->setTablePrefix('dbp_');
    try {
        [$site, , $page] = notFoundActivitySite();
        notFoundFormerAddress($site, $page, '/old-pricing');
        $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
        $this->travelTo($day);
        resolve(RecordNotFoundActivityAction::class)->execute($site, 'en', '/old-pricing');
        $reader = resolve(ReadActivityRangeAction::class);
        $siteIds = [(int) $site->getKey()];
        $expected = ['total' => 1, 'paths' => [['path' => '/old-pricing', 'count' => 1]]];
        if ($rollupFirst) {
            $this->travelTo($day->addDay());
            resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
        }

        expect($reader->notFoundPaths($siteIds, null, $day, $day, 1))->toBe($expected)
            ->and($reader->execute($siteIds, null, $day, $day, 1)->topNotFoundPaths)->toBe($expected['paths']);
        $this->travelTo($day->addDay());
        resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
        expect(ActivitySubjectDay::query()->where('site_id', $site->getKey())->where('subject_type', ActivityBucketSubjectEnum::NotFound)
            ->pluck('count', 'subject_key')->all())->toBe(['/old-pricing' => 1]);
        ActivityBucket::query()->where('site_id', $site->getKey())->delete();
        expect($reader->notFoundPaths($siteIds, null, $day, $day, 1))->toBe($expected)
            ->and($reader->execute($siteIds, null, $day, $day, 1)->topNotFoundPaths)->toBe($expected['paths']);
    } finally {
        DB::connection()->setTablePrefix('');
        foreach ($tables as $table) {
            Schema::rename('dbp_' . $table, $table);
        }
    }
})->with(['readers first' => false, 'rollup first' => true]);

it('groups equivalent not-found keys across sites in SQL before the range limit', function (): void {
    notFoundAddressCollation();
    [$site, , $page] = notFoundActivitySite();
    $secondSite = Site::factory()->language($site->language)->createOne();
    $secondPage = Page::factory()->site($secondSite)->createOne();
    notFoundFormerAddress($site, $page, '/old-contact');
    notFoundFormerAddress($secondSite, $secondPage, '/OLD-CONTACT');
    notFoundFormerAddress($site, $page, '/popular');
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $record = resolve(RecordNotFoundActivityAction::class);
    $record->execute($site, 'en', '/old-contact');
    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
    ActivityBucket::query()->delete();
    $record->execute($site, 'en', '/old-contact');
    $record->execute($secondSite, 'en', '/OLD-CONTACT');
    $record->execute($site, 'en', '/popular');
    $record->execute($site, 'en', '/popular');

    $reader = resolve(ReadActivityRangeAction::class);
    $siteIds = [(int) $site->getKey(), (int) $secondSite->getKey()];
    $result = $reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1);
    expect($result['total'])->toBe(5)
        ->and($result['paths'])->toHaveCount(1)
        ->and($result['paths'][0]['count'])->toBe(3)
        ->and($result['paths'][0]['path'])->toBeIn(['/old-contact', '/OLD-CONTACT'])
        ->and($reader->execute($siteIds, null, $day, $day->addDay(), 1)->topNotFoundPaths)->toBe($result['paths']);
});
