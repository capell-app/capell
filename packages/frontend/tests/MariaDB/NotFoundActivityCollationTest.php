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
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Run through phpunit.mariadb.xml with DB_CONNECTION=mysql against a disposable MariaDB
 * database, as in the repository's MariaDB workflow. SQLite cannot prove this identity rule.
 */
it('does not split collation-equivalent not-found requests between stored spellings or other before and after rollup', function (bool $historicalSpelling, bool $acrossBuckets): void {
    throw_unless(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), RuntimeException::class, 'Run the not-found collation proof against the MariaDB test server.');
    expect((string) DB::selectOne('SELECT VERSION() AS version')->version)->toContain('MariaDB');

    foreach ([[new PageUrl, 'url'], [new ActivityBucket, 'subject_key'], [new ActivitySubjectDay, 'subject_key']] as [$model, $column]) {
        // The address lookup, raw upsert and daily identity must use production's collation.
        expect(DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $model->getTable())
            ->where('COLUMN_NAME', $column)
            ->value('COLLATION_NAME'))->toBe('utf8mb4_unicode_ci');
    }

    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
        'capell.analytics.collection_enabled' => true,
        'capell.analytics.rate_limit_per_minute' => 1000,
    ]);
    RateLimiter::clear('capell-activity-not-found:' . hash_hmac('sha256', '127.0.0.1', (string) config('app.key')));
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $english = Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english], siteDomainData: [
        'domain' => 'notfound.example.test', 'scheme' => 'http', 'port' => 8125, 'path' => null,
    ])->createOne();
    $domain = $site->siteDomains()->sole();
    $page = Page::factory()->site($site)->withTranslations([$english])->published()->createOne([
        'content_structure_override' => ContentStructure::Html->value,
    ]);

    // An earlier matching row on another site must never supply this site's stored spelling.
    $other = Site::factory()->createOne();
    PageUrl::factory()->site($other)->createOne(['url' => '/oLd-CoNtAcT', 'status' => false]);

    $storedSpelling = $historicalSpelling ? '/Old-Contact' : '/old-contact';
    $address = PageUrl::factory()->site($site)->language($english)->page($page)->createOne([
        'url' => $storedSpelling, 'status' => false,
    ]);

    if ($historicalSpelling) {
        $address->delete();
        PageUrl::factory()->site($site)->language($english)->page($page)->createOne([
            'url' => '/old-contact', 'status' => false,
        ]);
    }

    // Request the newer spelling first: the lowest-ID stored address must still win.
    $this->get($domain->full_url . '/old-contact')->assertNotFound();
    if ($acrossBuckets) {
        $this->travelTo($day->addMinutes(5));
    }

    $this->get($domain->full_url . '/OLD-CONTACT')->assertNotFound();
    $this->get($domain->full_url . $storedSpelling)->assertNotFound();
    $this->get($domain->full_url . '/never-published')->assertNotFound();

    $buckets = ActivityBucket::query()
        ->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->oldest('bucket_started_at')
        ->orderBy('subject_key')
        ->get()
        ->map(static fn (ActivityBucket $bucket): array => [$bucket->subject_key, $bucket->count])
        ->all();
    expect($buckets)->toBe($acrossBuckets
        ? [[$storedSpelling, 1], [ActivitySource::OTHER, 1], [$storedSpelling, 2]]
        : [[ActivitySource::OTHER, 1], [$storedSpelling, 3]]);

    $reader = resolve(ReadActivityRangeAction::class);
    $expected = ['total' => 4, 'paths' => [['path' => $storedSpelling, 'count' => 3]]];
    expect($reader->notFoundPaths([(int) $site->getKey()], null, $day, $day, 10))->toBe($expected);

    $this->travelTo($day->addDay());
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-20');
    expect(ActivitySubjectDay::query()
        ->where('site_id', $site->getKey())
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)
        ->orderBy('subject_key')
        ->get()
        ->map(static fn (ActivitySubjectDay $subject): array => [$subject->subject_key, $subject->count])
        ->all())->toBe([[ActivitySource::OTHER, 1], [$storedSpelling, 3]])
        ->and($reader->notFoundPaths([(int) $site->getKey()], null, $day, $day, 10))->toBe($expected);

    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    expect($reader->notFoundPaths([(int) $site->getKey()], null, $day, $day, 10))->toBe($expected);
})->with([
    'one stored spelling, one bucket' => [false, false],
    'one stored spelling, separate buckets' => [false, true],
    'both stored spellings, one bucket' => [true, false],
    'both stored spellings, separate buckets' => [true, true],
]);

it('merges edited collation-equivalent addresses across completed and raw days before limiting', function (string $original, string $edited): void {
    throw_unless(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), RuntimeException::class, 'Run the not-found collation proof against the MariaDB test server.');
    expect((string) DB::selectOne('SELECT VERSION() AS version')->version)->toContain('MariaDB');
    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
        'capell.analytics.collection_enabled' => true,
        'capell.analytics.rate_limit_per_minute' => 1000,
    ]);
    RateLimiter::clear('capell-activity-not-found:' . hash_hmac('sha256', '127.0.0.1', (string) config('app.key')));
    $day = CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC');
    $this->travelTo($day);
    $english = Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english], siteDomainData: [
        'domain' => 'edited-notfound.example.test', 'scheme' => 'http', 'port' => 8125, 'path' => null,
    ])->createOne();
    $domain = $site->siteDomains()->sole();
    $page = Page::factory()->site($site)->withTranslations([$english])->published()->createOne([
        'content_structure_override' => ContentStructure::Html->value,
    ]);
    // Neither another site's spelling nor a newer duplicate may supply the display address.
    PageUrl::factory()->site(Site::factory()->createOne())->createOne(['url' => $original, 'status' => false]);
    $address = PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $original, 'status' => false]);
    PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $original, 'status' => false]);
    $this->get($domain->full_url . $original)->assertNotFound();

    $this->travelTo($day->addDay());
    $rollup = resolve(RollupActivitySubjectDaysAction::class);
    $rollup->execute('2026-11-20');
    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    $address->update(['url' => $edited]);
    $this->get($domain->full_url . $edited)->assertNotFound();

    $reader = resolve(ReadActivityRangeAction::class);
    $siteIds = [(int) $site->getKey()];
    $expected = ['total' => 2, 'paths' => [['path' => $edited, 'count' => 2]]];
    expect($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 10))->toBe($expected)
        ->and($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1))->toBe($expected)
        ->and($reader->execute($siteIds, null, $day, $day->addDay(), 1)->topNotFoundPaths)->toBe($expected['paths']);

    // Another spelling in a later bucket of the same day must also merge before the daily cap.
    $this->travelTo($day->addDay()->addMinutes(5));
    $address->update(['url' => $original]);
    $this->get($domain->full_url . $original)->assertNotFound();
    $this->travelTo($day->addDays(2));
    $rollup->execute('2026-11-21');
    // Re-running after a spelling edit must update the existing daily row's display too.
    $address->update(['url' => $edited]);
    $rollup->execute('2026-11-21');
    expect(ActivitySubjectDay::query()->where('site_id', $site->getKey())->whereDate('day', '2026-11-21')
        ->where('subject_type', ActivityBucketSubjectEnum::NotFound)->get()
        ->map(static fn (ActivitySubjectDay $row): array => [$row->subject_key, $row->count])->all())->toBe([[$edited, 2]]);
    ActivityBucket::query()->where('site_id', $site->getKey())->delete();
    expect($reader->notFoundPaths($siteIds, null, $day, $day->addDay(), 1))->toBe(['total' => 3, 'paths' => [['path' => $edited, 'count' => 3]]]);
})->with(['case-only edit' => ['/Old-Contact', '/old-contact'], 'accent-equivalent edit' => ['/Café', '/cafe']]);
