<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Activity\ActivityNotFoundSubject;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;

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
 * @return array{Site, SiteDomain}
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

    return [$site, $site->siteDomains()->sole()];
}

/** @return array<string, int> */
function notFoundBuckets(Site $site): array
{
    return ActivityBucket::query()
        ->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->pluck('count', 'subject_key')
        ->map(static fn (mixed $count): int => (int) $count)
        ->all();
}

it('counts each not-found answer under its path and reads it back, while a served page counts no not-found', function (): void {
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . '/old-pricing?utm_source=mail')->assertNotFound();
    $this->get($domain->full_url . '/old-pricing/')->assertNotFound();
    $this->get($domain->full_url . '/gone-page')->assertNotFound();
    $this->get($domain->full_url . '/about')->assertOk();

    expect(notFoundBuckets($site))->toEqualCanonicalizing(['/gone-page' => 1, '/old-pricing' => 2]);

    $today = CarbonImmutable::now('UTC');
    $paths = resolve(ReadActivityRangeAction::class)->notFoundPaths([(int) $site->getKey()], null, $today, $today, 10);
    $range = resolve(ReadActivityRangeAction::class)->execute([(int) $site->getKey()], null, $today, $today, 10);

    expect($paths)->toBe(['total' => 3, 'paths' => [['path' => '/old-pricing', 'count' => 2], ['path' => '/gone-page', 'count' => 1]]])
        ->and($range->notFound)->toBe(3)
        ->and($range->topNotFoundPaths)->toBe($paths['paths'])
        ->and($range->pageViews)->toBe(0);
});

it('never stores a path that could carry personal data, but keeps it in the total', function (string $path): void {
    [$site, $domain] = notFoundActivitySite();

    $this->get($domain->full_url . $path)->assertNotFound();

    $today = CarbonImmutable::now('UTC');

    expect(notFoundBuckets($site))->toBe([ActivitySource::OTHER => 1])
        ->and(resolve(ReadActivityRangeAction::class)->notFoundPaths([(int) $site->getKey()], null, $today, $today, 10))
        ->toBe(['total' => 1, 'paths' => []]);
})->with([
    'long number' => '/orders/12345678',
    'token' => '/password/reset/a8f3k2l9q0w8e7r6t5y4u3',
    'ip address' => '/hosts/10.0.0.1',
]);

it('keeps an email address in a path out of the stored key', function (): void {
    // The frontend route refuses such a path before the not-found page, so the subject rule is the backstop.
    expect(ActivityNotFoundSubject::storableKey('/users/jane%40example.com'))->toBe(ActivitySource::OTHER)
        ->and(ActivityNotFoundSubject::storableKey('/old-pricing/?a=1'))->toBe('/old-pricing');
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

it('caps the distinct paths a flood can add to one bucket, counting the rest as other', function (): void {
    [$site, $domain] = notFoundActivitySite();

    for ($i = 0; $i < ActivityNotFoundSubject::MAX_PATHS_PER_BUCKET + 3; $i++) {
        $this->get($domain->full_url . '/flood-' . $i)->assertNotFound();
    }

    $buckets = notFoundBuckets($site);

    expect($buckets)->toHaveCount(ActivityNotFoundSubject::MAX_PATHS_PER_BUCKET + 1)
        ->and($buckets[ActivitySource::OTHER])->toBe(3)
        ->and(array_sum($buckets))->toBe(ActivityNotFoundSubject::MAX_PATHS_PER_BUCKET + 3);
});

it('rolls a day of not-found paths up and reads them from the rollup once the raw buckets are gone', function (): void {
    [$site, $domain] = notFoundActivitySite();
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
