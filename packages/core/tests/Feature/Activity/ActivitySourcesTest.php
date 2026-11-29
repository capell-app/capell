<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Activity\ActivitySource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

it('keeps only a valid hostname as a referrer', function (mixed $host, ?string $expected): void {
    expect(ActivitySource::referrerKey($host))->toBe($expected);
})->with([
    'lowercased' => ['News.Example.COM', 'news.example.com'],
    'punycode' => ['xn--bcher-kva.de', 'xn--bcher-kva.de'],
    'a punycode top-level domain' => ['xn--d1acufc.xn--p1ai', 'xn--d1acufc.xn--p1ai'],
    'a reserved example top-level domain' => ['xn--bcher-kva.example', null],
    'with a path' => ['news.example.com/story', null],
    'with a port' => ['news.example.com:8080', null],
    'with user info' => ['jane@example.com', null],
    'an IPv6 literal' => ['[::1]', null],
    'with a space' => ['news example.com', null],
    'a label over 63 characters' => [str_repeat('a', 64) . '.example', null],
    'not a string' => [['news.example.com'], null],
    'empty' => ['', null],
    'a private IPv4 address' => ['192.168.1.20', null],
    'a public IPv4 address' => ['203.0.113.7', null],
    'a name with no dot' => ['janes-macbook', null],
    'a bare top-level domain' => ['com', null],
    'localhost' => ['localhost', null],
    'under localhost' => ['app.localhost', null],
    'an mDNS name' => ['jane-laptop.local', null],
    'a home network name' => ['router.lan', null],
    'under home' => ['nas.home', null],
    'under corp' => ['wiki.corp', null],
    'under internal' => ['wiki.corp.internal', null],
    'under localdomain' => ['printer.localdomain', null],
    'under intranet' => ['hr.intranet', null],
    'under home.arpa' => ['nas.home.arpa', null],
    'under arpa' => ['20.1.168.192.in-addr.arpa', null],
    'an IP address in a nip.io name' => ['10.0.0.5.nip.io', null],
    'an IP address in an sslip.io name' => ['192-168-1-20.sslip.io', null],
    'a trailing dot is removed' => ['News.Example.com.', 'news.example.com'],
    'two trailing dots' => ['news.example.com..', null],
    'a newer gTLD' => ['news.example.app', 'news.example.app'],
    'a public name ending in a local word' => ['the.local.news', 'the.local.news'],
    'a public name with a few digits' => ['web2.example.com', 'web2.example.com'],
    'a public name with a date' => ['2026-11-29.example.com', '2026-11-29.example.com'],
    'a longer digit run is not an IP address' => ['web-1234-5-6-7.example.com', 'web-1234-5-6-7.example.com'],
    // A private name under a delegated top-level domain cannot be told apart by its name.
    'a router name under a delegated TLD' => ['fritz.box', 'fritz.box'],
]);

it('keeps campaign values of allowed characters and drops addresses, markup and account-like digits', function (mixed $source, mixed $medium, mixed $campaign, ?string $expected): void {
    expect(ActivitySource::campaignKey($source, $medium, $campaign))->toBe($expected);
})->with([
    'normalised' => ['  Newsletter ', 'E-Mail', 'Autumn   Sale_2026', 'newsletter|e-mail|autumn sale_2026'],
    'source alone' => ['google', null, null, 'google||'],
    'no source' => [null, 'email', 'autumn', null],
    'an email address source' => ['jane.smith@example.com', 'email', 'autumn', null],
    'a web address source' => ['https://example.com/?ref=jane', null, null, null],
    'a phone number source' => ['+44 7700 900123', null, null, null],
    'five digits in a row' => ['order 12345', null, null, null],
    'ten digits in all' => ['a1b2c3d4e5f6g7h8i9j0', null, null, null],
    'four digits keep' => ['spring 2026', null, null, 'spring 2026||'],
    'over 60 characters' => [str_repeat('a', 61), null, null, null],
    'markup' => ['news<script>', null, null, null],
    'the separator' => ['news|letter', null, null, null],
    'a dropped medium and campaign' => ['newsletter', 'jane@example.com', 'customer 1234567', 'newsletter||'],
    // The rules check characters and digits, not meaning; the privacy guide tells site owners so.
    'a bare domain is kept' => ['example.com', null, null, 'example.com||'],
    'a name is kept' => ['jane smith', null, null, 'jane smith||'],
    'not a string' => [['newsletter'], null, null, null],
]);

it('reads a stored campaign back into its parts', function (): void {
    expect(ActivitySource::campaignParts('newsletter||autumn sale'))
        ->toBe(['source' => 'newsletter', 'medium' => '', 'campaign' => 'autumn sale']);
});

it('counts a source once per UTC day and adds to it atomically', function (): void {
    $site = Site::factory()->createOne();
    $action = resolve(RecordActivitySourceAction::class);

    // 00:30 in London on 30 March is 23:30 UTC the day before.
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'news.example.com', CarbonImmutable::parse('2026-03-30 00:30:00 Europe/London'));
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'news.example.com', CarbonImmutable::parse('2026-03-29 23:59:59 UTC'));
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'news.example.com', CarbonImmutable::parse('2026-03-30 00:00:00 UTC'));
    $action->execute($site, 'en', ActivitySourceTypeEnum::Campaign, 'news.example.com', CarbonImmutable::parse('2026-03-30 00:00:00 UTC'));

    expect(ActivitySourceDay::query()->orderBy('day')->orderBy('source_type')->get()
        ->map(fn (ActivitySourceDay $day): array => [$day->day->toDateString(), $day->source_type, $day->count])
        ->all())->toBe([
            ['2026-03-29', ActivitySourceTypeEnum::Referrer, 2],
            ['2026-03-30', ActivitySourceTypeEnum::Campaign, 1],
            ['2026-03-30', ActivitySourceTypeEnum::Referrer, 1],
        ]);
});

it('counts new names under (other) once a day holds the most it may, and keeps counting known ones', function (): void {
    $site = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $action = resolve(RecordActivitySourceAction::class);
    $today = CarbonImmutable::parse('2026-11-29 12:00:00 UTC');

    for ($name = 1; $name <= ActivitySource::MAX_NAMES_PER_DAY; $name++) {
        $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'site-' . $name . '.example', $today);
    }

    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'late.example', $today);
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'later.example', $today);
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'site-1.example', $today);
    // Another site, language, type or day has its own room.
    $action->execute($otherSite, 'en', ActivitySourceTypeEnum::Referrer, 'late.example', $today);
    $action->execute($site, 'cy', ActivitySourceTypeEnum::Referrer, 'late.example', $today);
    $action->execute($site, 'en', ActivitySourceTypeEnum::Campaign, 'late||', $today);
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'late.example', $today->addDay());

    $count = static fn (string $key, ?Site $for = null): ?int => ActivitySourceDay::query()
        ->where('site_id', ($for ?? $site)->getKey())
        ->where('language', 'en')
        ->where('source_type', ActivitySourceTypeEnum::Referrer)
        ->whereDate('day', '2026-11-29')
        ->where('source_key', $key)
        ->value('count');

    expect($count(ActivitySource::OTHER))->toBe(2)
        ->and($count('late.example'))->toBeNull()
        ->and($count('site-1.example'))->toBe(2)
        ->and($count('late.example', $otherSite))->toBe(1)
        ->and(ActivitySourceDay::query()->where('language', 'cy')->value('source_key'))->toBe('late.example')
        ->and(ActivitySourceDay::query()->where('source_type', ActivitySourceTypeEnum::Campaign)->value('source_key'))->toBe('late||')
        ->and(ActivitySourceDay::query()->whereDate('day', '2026-11-30')->value('source_key'))->toBe('late.example');
});

it('prunes daily source counts with the daily metric rollups', function (): void {
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $site = Site::factory()->createOne();
    $action = resolve(RecordActivitySourceAction::class);
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'old.example', CarbonImmutable::now('UTC')->subDays(31));
    $action->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'kept.example', CarbonImmutable::now('UTC')->subDays(29));

    expect(resolve(PruneMetricDailyRollupsAction::class)->execute(days: 30, pretend: true))->toBe(1)
        ->and(ActivitySourceDay::query()->count())->toBe(2);

    // The console passes options as strings.
    artisanCommand('capell:metrics:prune', ['--days' => '30'])->expectsOutputToContain('Pruned 1 ')->assertSuccessful()->run();

    expect(ActivitySourceDay::query()->pluck('source_key')->all())->toBe(['kept.example']);
});

it('registers and protects daily source storage, which holds no visitor identifier', function (): void {
    expect(Schema::getColumnListing('activity_source_days'))
        ->toEqualCanonicalizing(['id', 'site_id', 'language', 'day', 'source_type', 'source_key', 'count'])
        ->and(CapellCore::getMigrations())->toContain('2026_11_29_000010_create_activity_source_days_table')
        ->and(CapellCore::getProtectedTables())->toContain('activity_source_days');
});
