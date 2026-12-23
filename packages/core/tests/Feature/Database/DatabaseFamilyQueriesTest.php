<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Actions\Metrics\StoreMetricDailyRollupAction;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\IdempotencyClaimState;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Enums\Metrics\MetricPointState;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\IdempotencyKey;
use Capell\Core\Models\Media;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Idempotency\IdempotencyKeyStore;
use Capell\Core\Support\Install\Cli\InstallUserPrompter;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/*
 * Queries that one database accepts and another refuses. The portability cells run this file on every advertised
 * database, so each of these fails there, on PostgreSQL, when its query goes back to what only the others accept.
 */

/** The schema changes below run inside the test's transaction, which PostgreSQL rolls back and MySQL would commit. */
function onPostgresql(): bool
{
    return DB::connection()->getDriverName() === 'pgsql';
}

it('reads the default domain of a site', function (): void {
    $site = Site::factory()->createOne();
    SiteDomain::factory()->for($site)->createOne(['default' => false]);
    $default = SiteDomain::factory()->for($site)->createOne(['default' => true]);
    SiteDomain::factory()->for($site)->createOne(['default' => false]);

    expect($site->fresh()?->siteDomain?->is($default))->toBeTrue()
        ->and(Site::query()->with('siteDomain')->findOrFail($site->getKey())->siteDomain?->is($default))->toBeTrue();
});

it('finds attachments from either side of a numeric key', function (): void {
    $page = Page::factory()->createOne();
    $otherPage = Page::factory()->site($page->site)->createOne();
    $media = Media::factory()->model($page)->createOne();
    $attachment = AssetAttachment::query()->create([
        'related_type' => $page->getMorphClass(), 'related_id' => $page->getKey(),
        'asset_type' => $media->getMorphClass(), 'asset_id' => $media->getKey(),
        'order' => 1,
    ]);

    $stored = $attachment->fresh();

    expect((string) $stored?->getAttribute('related_id'))->toBe((string) $page->getKey())
        ->and((string) $stored?->getAttribute('asset_id'))->toBe((string) $media->getKey())
        ->and($page->assets()->sole()->is($attachment))->toBeTrue()
        ->and(Page::query()->with('assets')->findOrFail($page->getKey())->assets)->toHaveCount(1)
        ->and(Page::query()->whereHas('assets')->pluck('id')->all())->toBe([$page->getKey()])
        ->and(Page::query()->whereDoesntHave('assets')->pluck('id')->all())->toContain($otherPage->getKey())
        ->and(Page::query()->withCount('assets')->whereKey($page->getKey())->firstOrFail()->getAttribute('assets_count'))->toBe(1)
        ->and(Media::query()->whereHas('assetRelations')->pluck('id')->all())->toBe([$media->getKey()])
        ->and(Media::query()->with('assetRelations')->findOrFail($media->getKey())->assetRelations)->toHaveCount(1)
        ->and(AssetAttachment::query()->whereHasMorph('related', [Page::class])->count())->toBe(1);
});

it('counts repeated visits and arrivals', function (): void {
    $site = Site::factory()->createOne();
    $time = CarbonImmutable::parse('2026-08-06 12:04:00 UTC');

    $visit = static function () use ($site, $time): void {
        resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', $time);
        resolve(RecordActivitySourceAction::class)->execute($site, 'en', ActivitySourceTypeEnum::Referrer, 'example.org', $time);
    };

    $visit();
    $visit();

    expect(ActivityBucket::query()->sole()->count)->toBe(2)
        ->and(ActivitySourceDay::query()->sole()->count)->toBe(2);
});

it('reports a key in progress when another caller claims it first', function (): void {
    $claimed = false;
    $table = (new IdempotencyKey)->getTable();

    // The other caller's row arrives between this caller's look and its own insert.
    DB::listen(static function (QueryExecuted $query) use (&$claimed, $table): void {
        if ($claimed || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, $table)) {
            return;
        }

        $claimed = true;
        IdempotencyKey::query()->create([
            'key' => 'order:42', 'payload_hash' => hash('sha256', 'order'), 'status' => 'pending',
            'claim_token' => hash('sha256', 'other'), 'expires_at' => now()->addMinutes(10),
        ]);
    });

    expect((new IdempotencyKeyStore)->claim('order:42', hash('sha256', 'order'), 600)->state)->toBe(IdempotencyClaimState::InProgress)
        ->and($claimed)->toBeTrue();
});

it('offers an existing user whatever the case of the typed name', function (): void {
    $user = User::factory()->createOne(['name' => 'Ada Lovelace', 'email' => 'Ada@Example.test']);
    $prompter = new InstallUserPrompter(static fn (): null => null, static fn (): null => null, static fn (): null => null);

    expect(array_keys($prompter->existingUserOptions(User::class, 'ada l')))->toBe([$user->getKey()])
        ->and(array_keys($prompter->existingUserOptions(User::class, 'ADA@')))->toBe([$user->getKey()]);
});

it('matches an expression whatever the case, with its own bindings first', function (): void {
    User::factory()->createOne(['name' => 'Ada Lovelace']);
    $query = User::query()->where('name', '!=', 'nobody');

    new SqlFragment('COALESCE(name, ?)', ['none'])->applyWhereLike($query->getQuery(), 'ADA%');

    expect($query->where('id', '>', 0)->count())->toBe(1);
});

it('drops the padding PostgreSQL adds to short text', function (): void {
    $attachments = TableName::resolve('asset_attachments');
    $rollups = TableName::resolve('metric_daily_rollups');
    $keys = TableName::resolve('capell_idempotency_keys');

    if (onPostgresql()) {
        Schema::table($attachments, static function (Blueprint $table): void {
            $table->char('related_id', 36)->change();
            $table->char('asset_id', 36)->change();
        });
        Schema::table($rollups, static fn (Blueprint $table) => $table->char('currency', 3)->default('')->change());
        Schema::table($keys, static fn (Blueprint $table) => $table->char('payload_hash', 64)->change());
    }

    DB::table($attachments)->insert(['related_type' => 'page', 'related_id' => '9', 'asset_type' => 'media', 'asset_id' => '12', 'order' => 0]);

    (require dirname(__DIR__, 3) . '/database/migrations/2026_12_23_000010_store_short_text_without_padding_on_postgresql.php')->up();

    $stored = DB::table($attachments)->sole();
    $currency = collect(Schema::getColumns($rollups))->firstWhere('name', 'currency');

    expect($stored->related_id)->toBe('9')
        ->and($stored->asset_id)->toBe('12')
        ->and($currency['type_name'] ?? null)->not->toBe('bpchar')
        ->and(Schema::getColumnType($keys, 'payload_hash'))->not->toBe('bpchar')
        ->and($currency['nullable'] ?? null)->toBeFalse()
        ->and((string) ($currency['default'] ?? ''))->toStartWith("''");
});

it('updates a daily total that has no currency', function (): void {
    $definition = resolve(ActivityBucketsDailyMetricsCollector::class)->definitions()[0];
    $site = Site::factory()->createOne();
    $run = resolve(StoreMetricCollectionRunAction::class)->execute(
        day: '2026-08-06',
        ownerPackage: $definition->identity->ownerPackage,
        collectorKey: $definition->identity->collectorKey,
        definitionHash: $definition->semanticHash(),
        status: MetricCollectionRunStatus::Started,
        startedAt: CarbonImmutable::parse('2026-08-07 00:05:00 UTC'),
    );
    $rollup = resolve(StoreMetricDailyRollupAction::class)->execute(
        run: $run,
        definition: $definition,
        day: '2026-08-06',
        scope: MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC'),
        state: MetricPointState::Present,
        value: MetricValueData::integer(9),
        siteId: (int) $site->getKey(),
    );

    $stored = MetricDailyRollup::query()->whereKey($rollup->getKey())->firstOrFail();
    $stored->update(['value' => '12']);

    expect($stored->currency)->toBe('')
        ->and($stored->fresh()?->value)->toBe('12');
});

it('leaves the notifications table of an application Capell is embedded in alone', function (): void {
    config(['capell.install.mode' => InstallMode::Embedded->value]);

    if (onPostgresql()) {
        Schema::dropIfExists('notifications');
        Schema::create('notifications', static fn (Blueprint $table) => $table->text('data'));
    }

    expect(StoreNotificationDataAsJsonAction::run())->toBeFalse();

    if (onPostgresql()) {
        expect(Schema::getColumnType('notifications', 'data'))->toBe('text');
    }
});

it('stores notification data as JSON after migrations on PostgreSQL only', function (string $data, bool $isJson): void {
    if (! onPostgresql()) {
        expect(StoreNotificationDataAsJsonAction::run())->toBeFalse();

        return;
    }

    Schema::dropIfExists('notifications');
    Schema::create('notifications', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->text('data');
    });
    DB::table('notifications')->insert(['id' => '0197a7f0-0000-7000-8000-000000000001', 'data' => $data]);

    Event::dispatch(new MigrationsEnded('up', ['pretend' => true]));
    expect(Schema::getColumnType('notifications', 'data'))->toBe('text');

    Event::dispatch(new MigrationsEnded('up'));

    expect(Schema::getColumnType('notifications', 'data'))->toBe($isJson ? 'json' : 'text')
        ->and(DB::table('notifications')->value('data'))->toBe($data)
        ->and(StoreNotificationDataAsJsonAction::run())->toBeFalse();
})->with([
    'notifications' => ['{"format":"filament"}', true],
    'data that is not JSON is left alone' => ['not json', false],
]);
