<?php

declare(strict_types=1);

use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Exceptions\ScheduledPublicationRegistrationException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Frontend\Actions\InvalidateDueScheduledPublicationCachesAction;
use Capell\Frontend\Actions\PersistScheduledPublicationInvalidationCheckpointAction;
use Capell\Frontend\Settings\FrontendSettings;
use Capell\Frontend\Support\Cache\FragmentCache;
use Capell\Frontend\Tests\Fixtures\ScheduledPublicationEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-07-23 12:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('invalidates page and fragment caches when scheduled visibility becomes effective', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $blueprint = Blueprint::factory()->page()->create();

    $publishing = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'publishing')
        ->create(['visible_from' => CarbonImmutable::now()->subMinute()]);
    $expiring = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'expiring')
        ->create([
            'visible_from' => CarbonImmutable::now()->subDay(),
            'visible_until' => CarbonImmutable::now()->subSeconds(30),
        ]);
    $future = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'future')
        ->create(['visible_from' => CarbonImmutable::now()->addMinute()]);

    $fragments = resolve(FragmentCache::class);

    foreach ([$publishing, $expiring, $future] as $page) {
        $fragments->remember(
            'scheduled-publication-' . $page->id,
            static fn (): string => 'cached',
            surrogateKeys: ['page-' . $page->id],
        );
    }

    $invalidated = InvalidateDueScheduledPublicationCachesAction::run();

    expect($invalidated)->toBe(2)
        ->and(readScheduledPublicationFragment($publishing))->toBe('regenerated')
        ->and(readScheduledPublicationFragment($expiring))->toBe('regenerated')
        ->and(readScheduledPublicationFragment($future))->toBe('cached')
        ->and(resolve(FrontendSettings::class)->refresh()->scheduled_publication_invalidation_checkpoint)
        ->toBe(CarbonImmutable::now()->toIso8601String());
});

it('tells listeners which page left public view when its scheduled expiry passes', function (): void {
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $blueprint = Blueprint::factory()->page()->create();
    $publishing = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'publishing')
        ->create(['visible_from' => CarbonImmutable::now()->subMinute()]);
    $expiring = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'expiring')
        ->create([
            'visible_from' => CarbonImmutable::now()->subDay(),
            'visible_until' => CarbonImmutable::now()->subSeconds(30),
        ]);
    $briefly = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'briefly')
        ->create([
            'visible_from' => CarbonImmutable::now()->subMinute(),
            'visible_until' => CarbonImmutable::now()->subSeconds(10),
        ]);
    $stillPublic = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'still-public')
        ->create([
            'visible_from' => CarbonImmutable::now()->subMinute(),
            'visible_until' => CarbonImmutable::now()->addDay(),
        ]);
    /** @var array<int, FrontendSurrogateKeysInvalidated> $events */
    $events = [];
    Event::listen(FrontendSurrogateKeysInvalidated::class, static function (FrontendSurrogateKeysInvalidated $event) use (&$events): void {
        $events[] = $event;
    });

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(4);

    $eventFor = static function (Page $page) use (&$events): FrontendSurrogateKeysInvalidated {
        $matches = array_values(array_filter(
            $events,
            static fn (FrontendSurrogateKeysInvalidated $event): bool => in_array('page-' . $page->id, $event->surrogateKeys, true),
        ));
        expect($matches)->toHaveCount(1);

        return $matches[0];
    };

    foreach ([$publishing, $expiring, $briefly, $stillPublic] as $page) {
        // Publishing and expiry keep sending the same keys to every listener.
        expect($eventFor($page)->surrogateKeys)->toBe(['page-' . $page->id, 'site-' . $site->id, 'lang-en']);
    }

    foreach ([$expiring, $briefly] as $page) {
        expect($eventFor($page)->withdrawal)->toEqual(new PublicModelWithdrawalData($page->getMorphClass(), $page->id));
    }

    expect($eventFor($publishing)->withdrawal)->toBeNull()
        ->and($eventFor($stillPublic)->withdrawal)->toBeNull();
});

it('resumes from its checkpoint without repeatedly invalidating older transitions', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $blueprint = Blueprint::factory()->page()->create();
    $page = Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'scheduled')
        ->create(['visible_from' => CarbonImmutable::now()->subMinute()]);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1);

    resolve(FragmentCache::class)->remember(
        'scheduled-publication-' . $page->id,
        static fn (): string => 'cached again',
        surrogateKeys: ['page-' . $page->id],
    );

    CarbonImmutable::setTestNow('2026-07-23 12:05:00');

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(0)
        ->and(readScheduledPublicationFragment($page))->toBe('cached again');
});

it('keeps its durable checkpoint across a cache flush', function (): void {
    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(0);

    Cache::flush();
    app()->forgetInstance(FrontendSettings::class);
    CarbonImmutable::setTestNow('2026-07-23 12:05:00');

    $page = makeScheduledPublicationPage(CarbonImmutable::now()->subMinutes(3));
    cacheScheduledPublicationFragment($page);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1)
        ->and(readScheduledPublicationFragment($page))->toBe('regenerated');
});

it('scans from a valid checkpoint after long scheduler downtime', function (): void {
    setScheduledPublicationCheckpoint(CarbonImmutable::now()->subHours(4)->toIso8601String());

    $page = makeScheduledPublicationPage(CarbonImmutable::now()->subHours(3));
    cacheScheduledPublicationFragment($page);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1)
        ->and(readScheduledPublicationFragment($page))->toBe('regenerated');
});

it('overlaps valid checkpoint scans by five seconds', function (): void {
    $checkpoint = CarbonImmutable::now()->subMinute();
    setScheduledPublicationCheckpoint($checkpoint->toIso8601String());

    $insideOverlap = makeScheduledPublicationPage($checkpoint->subSeconds(5));
    $outsideOverlap = makeScheduledPublicationPage($checkpoint->subSeconds(6));
    cacheScheduledPublicationFragment($insideOverlap);
    cacheScheduledPublicationFragment($outsideOverlap);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1)
        ->and(readScheduledPublicationFragment($insideOverlap))->toBe('regenerated')
        ->and(readScheduledPublicationFragment($outsideOverlap))->toBe('cached');
});

it('normalizes a cross-offset checkpoint before scanning scheduled transitions', function (): void {
    $checkpoint = '2026-10-25T01:00:00+01:00';
    $until = CarbonImmutable::parse('2026-10-25T00:05:00+00:00');
    setScheduledPublicationCheckpoint($checkpoint);

    $page = makeScheduledPublicationPage(
        CarbonImmutable::parse('2026-10-25T00:01:00+00:00'),
    );
    cacheScheduledPublicationFragment($page);

    Event::listen(
        FrontendSurrogateKeysInvalidated::class,
        static function () use ($checkpoint): void {
            expect(scheduledPublicationCheckpointPayload())->toBe($checkpoint);
        },
    );

    expect(InvalidateDueScheduledPublicationCachesAction::run($until))->toBe(1)
        ->and(readScheduledPublicationFragment($page))->toBe('regenerated')
        ->and(scheduledPublicationCheckpointPayload())->toBe($until->toIso8601String());
});

it('falls back to a two-minute scan for unusable checkpoints', function (?string $checkpoint): void {
    setScheduledPublicationCheckpoint($checkpoint);

    $insideFallback = makeScheduledPublicationPage(CarbonImmutable::now()->subSeconds(120));
    $outsideFallback = makeScheduledPublicationPage(CarbonImmutable::now()->subSeconds(121));
    cacheScheduledPublicationFragment($insideFallback);
    cacheScheduledPublicationFragment($outsideFallback);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1)
        ->and(readScheduledPublicationFragment($insideFallback))->toBe('regenerated')
        ->and(readScheduledPublicationFragment($outsideFallback))->toBe('cached');
})->with([
    'missing checkpoint' => null,
    'malformed checkpoint' => 'not-a-checkpoint',
    'future checkpoint' => fn (): string => CarbonImmutable::now()->addMinute()->toIso8601String(),
]);

it('does not advance its checkpoint when invalidation fails', function (): void {
    $checkpoint = CarbonImmutable::now()->subMinutes(5)->toIso8601String();
    setScheduledPublicationCheckpoint($checkpoint);

    makeScheduledPublicationPage(CarbonImmutable::now()->subMinute());

    Event::listen(
        FrontendSurrogateKeysInvalidated::class,
        static function (): never {
            throw new RuntimeException('Scheduled publication invalidation failed.');
        },
    );

    expect(fn (): int => InvalidateDueScheduledPublicationCachesAction::run())
        ->toThrow(RuntimeException::class, 'Scheduled publication invalidation failed.')
        ->and(scheduledPublicationCheckpointPayload())->toBe($checkpoint);
});

it('does not advance its durable checkpoint when the settings write fails', function (): void {
    $checkpoint = CarbonImmutable::now()->subMinutes(5)->toIso8601String();
    setScheduledPublicationCheckpoint($checkpoint);

    $page = makeScheduledPublicationPage(CarbonImmutable::now()->subMinute());
    cacheScheduledPublicationFragment($page);

    PersistScheduledPublicationInvalidationCheckpointAction::shouldRun()
        ->once()
        ->andThrow(new RuntimeException('Scheduled publication checkpoint write failed.'));

    expect(fn (): int => InvalidateDueScheduledPublicationCachesAction::run())
        ->toThrow(RuntimeException::class, 'Scheduled publication checkpoint write failed.')
        ->and(readScheduledPublicationFragment($page))->toBe('regenerated')
        ->and(scheduledPublicationCheckpointPayload())->toBe($checkpoint);
});

it('does not overwrite a concurrent frontend settings update when persisting its checkpoint', function (): void {
    setScheduledPublicationCheckpoint(CarbonImmutable::now()->subMinutes(5)->toIso8601String());

    makeScheduledPublicationPage(CarbonImmutable::now()->subMinute());

    Event::listen(
        FrontendSurrogateKeysInvalidated::class,
        static function (): void {
            $settings = new FrontendSettings;
            $settings->minify_html = false;
            $settings->save();
        },
    );

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(1)
        ->and(resolve(FrontendSettings::class)->minify_html)->toBeFalse()
        ->and(scheduledPublicationCheckpointPayload())->toBe(CarbonImmutable::now()->toIso8601String());
});

it('replaces a primed settings cache after persisting its checkpoint', function (): void {
    $oldCheckpoint = CarbonImmutable::now()->subMinutes(5)->toIso8601String();
    $newCheckpoint = CarbonImmutable::now()->toIso8601String();
    setScheduledPublicationCheckpoint($oldCheckpoint);

    expect(resolve(FrontendSettings::class)->scheduled_publication_invalidation_checkpoint)
        ->toBe($oldCheckpoint);

    PersistScheduledPublicationInvalidationCheckpointAction::run($newCheckpoint);

    expect(resolve(FrontendSettings::class)->scheduled_publication_invalidation_checkpoint)
        ->toBe($newCheckpoint);
});

function makeScheduledPublicationPage(CarbonImmutable $visibleFrom): Page
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $blueprint = Blueprint::factory()->page()->create();

    return Page::factory()
        ->site($site)
        ->type($blueprint)
        ->withTranslations($language, [], slug: 'scheduled-' . $visibleFrom->getTimestamp())
        ->create(['visible_from' => $visibleFrom]);
}

function cacheScheduledPublicationFragment(Page $page): void
{
    resolve(FragmentCache::class)->remember(
        'scheduled-publication-' . $page->id,
        static fn (): string => 'cached',
        surrogateKeys: ['page-' . $page->id],
    );
}

function setScheduledPublicationCheckpoint(?string $checkpoint): void
{
    $settings = resolve(FrontendSettings::class);
    $settings->scheduled_publication_invalidation_checkpoint = $checkpoint;
    $settings->save();
}

function scheduledPublicationCheckpointPayload(): mixed
{
    return resolve(FrontendSettings::class)
        ->getRepository()
        ->getPropertiesInGroup(FrontendSettings::group())['scheduled_publication_invalidation_checkpoint'];
}

function readScheduledPublicationFragment(Page $page): mixed
{
    return resolve(FragmentCache::class)->remember(
        'scheduled-publication-' . $page->id,
        static fn (): string => 'regenerated',
    );
}

it('has standalone indexes so the site-less scheduled scan can use an index', function (): void {
    $indexed = collect(Schema::getIndexes((new Page)->getTable()))
        ->filter(fn (array $index): bool => count($index['columns']) === 1)
        ->map(fn (array $index): string => $index['columns'][0])
        ->all();

    expect($indexed)->toContain('visible_from')->toContain('visible_until');
});

it('leaves a recent checkpoint alone on an idle tick and advances an old one', function (): void {
    $recent = CarbonImmutable::now()->subMinute()->toIso8601String();
    setScheduledPublicationCheckpoint($recent);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(0)
        ->and(scheduledPublicationCheckpointPayload())->toBe($recent);

    $old = CarbonImmutable::now()->subMinutes(20)->toIso8601String();
    setScheduledPublicationCheckpoint($old);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(0)
        ->and(scheduledPublicationCheckpointPayload())->toBe(CarbonImmutable::now()->toIso8601String());
});

it('clears a registered package model when its scheduled publication or expiry passes', function (): void {
    [$publishing, $expiring] = registerScheduledPublicationEntries();

    Event::fake([FrontendSurrogateKeysInvalidated::class]);

    expect(InvalidateDueScheduledPublicationCachesAction::run())->toBe(2);

    $withdrawals = collect(Event::dispatched(FrontendSurrogateKeysInvalidated::class))
        ->mapWithKeys(static fn (array $call): array => [implode(',', $call[0]->surrogateKeys) => $call[0]->withdrawal]);

    expect($withdrawals->keys()->all())->toEqualCanonicalizing([
        'scheduled-entry-' . $publishing->id . ',site-7',
        'scheduled-entry-' . $expiring->id . ',site-7',
    ])
        ->and($withdrawals['scheduled-entry-' . $publishing->id . ',site-7'])->toBeNull()
        ->and($withdrawals['scheduled-entry-' . $expiring->id . ',site-7'])->toEqual(PublicModelWithdrawalData::forModel($expiring));
});

it('purges the cached fragments of a registered package model once it goes live or expires', function (): void {
    [$publishing, $expiring, $future] = registerScheduledPublicationEntries();

    InvalidateDueScheduledPublicationCachesAction::run();

    $fragments = resolve(FragmentCache::class);
    $read = static fn (ScheduledPublicationEntry $entry): mixed => $fragments->remember('scheduled-entry-' . $entry->id, static fn (): string => 'regenerated');

    expect($read($publishing))->toBe('regenerated')
        ->and($read($expiring))->toBe('regenerated')
        ->and($read($future))->toBe('cached');
});

it('refuses a scheduled-publication registration after boot or for a class that is not a scheduled model', function (): void {
    $registry = resolve(ScheduledPublicationRegistry::class);

    expect(fn () => $registry->register(ScheduledPublicationEntry::class))
        ->toThrow(ScheduledPublicationRegistrationException::class, 'after boot')
        ->and(fn () => resolve(PackageSurfaceRegistrar::class)->duringPackageInstallation(
            static fn () => $registry->register(Page::class),
        ))->toThrow(ScheduledPublicationRegistrationException::class, 'must be an Eloquent model implementing')
        ->and($registry->models())->toBe([]);
});

/**
 * A registered package table holding one entry going live, one expiring and one still
 * scheduled, each with a cached fragment tagged by its own surrogate key.
 *
 * @return array{ScheduledPublicationEntry, ScheduledPublicationEntry, ScheduledPublicationEntry}
 */
function registerScheduledPublicationEntries(): array
{
    Schema::create(ScheduledPublicationEntry::TABLE, function (TableBlueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->timestamp('visible_from')->nullable();
        $table->timestamp('visible_until')->nullable();
        $table->timestamps();
    });
    Relation::morphMap(['scheduled-publication-entry' => ScheduledPublicationEntry::class]);
    resolve(PackageSurfaceRegistrar::class)->duringPackageInstallation(
        static fn () => resolve(ScheduledPublicationRegistry::class)->register(ScheduledPublicationEntry::class),
    );

    $entries = [
        ScheduledPublicationEntry::query()->create(['site_id' => 7, 'visible_from' => CarbonImmutable::now()->subMinute()]),
        ScheduledPublicationEntry::query()->create(['site_id' => 7, 'visible_from' => CarbonImmutable::now()->subDay(), 'visible_until' => CarbonImmutable::now()->subSeconds(30)]),
        ScheduledPublicationEntry::query()->create(['site_id' => 7, 'visible_from' => CarbonImmutable::now()->addMinute()]),
    ];

    foreach ($entries as $entry) {
        resolve(FragmentCache::class)->remember('scheduled-entry-' . $entry->id, static fn (): string => 'cached', surrogateKeys: ['scheduled-entry-' . $entry->id]);
    }

    return $entries;
}
