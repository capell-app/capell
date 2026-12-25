<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivitySourceAction;
use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Actions\Metrics\StoreMetricDailyRollupAction;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Core\Actions\PublicRead\WithdrawPublicReadProjectionsAction;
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
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\Idempotency\IdempotencyKeyStore;
use Capell\Core\Support\Install\Cli\InstallUserPrompter;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;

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

it('loads attachments without a bound value for each record where numbers may be compared with text', function (): void {
    $pages = Page::factory()->count(2)->createMany();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $pages->load('assets');

    // MySQL and MariaDB stop at 65,535 bound values, so there only the record's type is bound.
    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(DB::getQueryLog()[0]['bindings'])->toHaveCount(onPostgresql() ? 3 : 1);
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

/** @return array<string, mixed> */
function keysOnTheirOwnConnection(string $database = ':memory:'): array
{
    // A transaction around the test would hide the keys from other callers, so this connection has none.
    $config = DB::connection()->getDriverName() === 'sqlite' || $database === ':memory:'
        ? ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']
        : DB::connection()->getConfig();
    $config = [...$config, 'name' => 'claims', 'prefix' => 'claims_' . bin2hex(random_bytes(4)) . '_'];
    config(['database.connections.claims' => $config]);

    Schema::connection('claims')->create((new IdempotencyKey)->getTable(), static function (Blueprint $table): void {
        $table->id();
        $table->string('key', 191)->unique('claims_key_' . bin2hex(random_bytes(4)));
        $table->string('payload_hash', 64);
        $table->string('status', 20);
        $table->string('claim_token', 64)->nullable();
        $table->longText('result')->nullable();
        $table->dateTime('expires_at')->nullable();
        $table->timestamps();
    });

    return $config;
}

it('lets one of several callers have a key and tells the rest it is in progress', function (): void {
    $workspace = dirname(__DIR__, 5);
    $directory = sys_get_temp_dir() . '/capell-claims-' . bin2hex(random_bytes(6));
    mkdir($directory);
    touch($directory . '/claims.sqlite');
    $config = keysOnTheirOwnConnection($directory . '/claims.sqlite');
    file_put_contents($directory . '/connection.json', json_encode($config, JSON_THROW_ON_ERROR));

    $callers = array_map(static fn (int $caller): Process => new Process([
        PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/idempotency-key-claimer.php', $workspace, $directory, (string) $caller, '40',
    ]), range(1, 4));

    try {
        array_walk($callers, static fn (Process $caller) => $caller->start());
        // A ceiling for a caller that never starts, not a measure of how fast they start.
        $until = hrtime(true) + 30_000_000_000;

        while (count(glob($directory . '/ready-*') ?: []) < count($callers) && hrtime(true) < $until) {
            Sleep::usleep(10_000);
        }

        file_put_contents($directory . '/start.part', (string) (microtime(true) + 0.1));
        rename($directory . '/start.part', $directory . '/start');

        $told = array_map(static function (Process $caller): array {
            $caller->wait();

            return (array) json_decode($caller->getOutput() ?: json_encode([$caller->getErrorOutput()], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }, $callers);

        foreach (range(0, 39) as $key) {
            expect(collect($told)->pluck($key)->sort()->values()->all())->toBe(['Acquired', 'InProgress', 'InProgress', 'InProgress']);
        }
    } finally {
        array_walk($callers, static fn (Process $caller) => $caller->stop(5));
        Schema::connection('claims')->dropIfExists((new IdempotencyKey)->getTable());
        DB::purge('claims');
        array_map(unlink(...), glob($directory . '/*') ?: []);
        rmdir($directory);
    }
});

it('claims a key again after the database refused it, and passes on an error that stays', function (int $refusals, bool $inOwnTransaction, string $outcome): void {
    keysOnTheirOwnConnection();
    $default = config('database.default');
    config(['database.default' => 'claims']);
    $inserts = 0;

    DB::connection('claims')->beforeExecuting(static function (string $sql) use (&$inserts, $refusals): void {
        throw_if(str_starts_with($sql, 'insert') && ++$inserts <= $refusals, QueryException::class, 'claims', $sql, [], new PDOException('Deadlock found when trying to get lock'));
    });

    $claim = static fn (): string => new IdempotencyKeyStore()->claim('order:42', hash('sha256', 'order'), 600)->state->name;

    try {
        $told = $inOwnTransaction ? DB::transaction($claim) : $claim();
    } catch (Throwable $throwable) {
        $told = $throwable::class;
    } finally {
        config(['database.default' => $default]);
        DB::purge('claims');
    }

    expect($told)->toBe($outcome);
})->with([
    'refused twice' => [2, false, 'Acquired'],
    'refused every time' => [PHP_INT_MAX, false, QueryException::class],
    // Laravel reports a deadlock inside a transaction this way, with or without the key store.
    "refused inside the caller's own transaction" => [1, true, DeadlockException::class],
]);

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

    DB::flushQueryLog();
    DB::enableQueryLog();
    (require dirname(__DIR__, 3) . '/database/migrations/2026_12_23_000010_store_short_text_without_padding_on_postgresql.php')->up();
    // PostgreSQL rewrites the whole table for each of these, and shuts readers out while it does.
    $rewrites = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_starts_with(strtolower((string) $entry['query']), 'alter table "' . $attachments . '"'))->count();

    $stored = DB::table($attachments)->sole();
    $currency = collect(Schema::getColumns($rollups))->firstWhere('name', 'currency');

    expect($stored->related_id)->toBe('9')
        ->and($stored->asset_id)->toBe('12')
        ->and($currency['type_name'] ?? null)->not->toBe('bpchar')
        ->and(Schema::getColumnType($keys, 'payload_hash'))->not->toBe('bpchar')
        ->and($currency['nullable'] ?? null)->toBeFalse()
        // MySQL 8 reports an empty default bare, the others in quotes, and PostgreSQL adds its type.
        ->and($currency['default'] ?? null)->toBeIn(['', "''", "''::character varying"])
        ->and($rewrites)->toBe(onPostgresql() ? 1 : 0);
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

/** MySQL and MariaDB keep a table made inside the test's transaction, and the suite would build its whole schema again. */
function keepsNewTables(): bool
{
    return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
}

/** The table Laravel's notifications:table migration creates. */
function createLaravelNotificationsTable(?Closure $data = null, ?string $connection = null): void
{
    Schema::connection($connection)->create('notifications', static function (Blueprint $table) use ($data): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $data instanceof Closure ? $data($table) : $table->text('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
}

/** @return array{type_name: string, nullable: bool, default: ?string} */
function notificationDataColumn(?string $connection = null): array
{
    $column = collect(Schema::connection($connection)->getColumns('notifications'))->firstWhere('name', 'data');
    throw_unless(is_array($column), RuntimeException::class, 'Expected a data column.');

    return ['type_name' => $column['type_name'], 'nullable' => $column['nullable'], 'default' => $column['default']];
}

/** Runs one new, empty migration, as a deploy does, and gives back the exit code. */
function migrateSomething(?string $connection = null): int
{
    $directory = sys_get_temp_dir() . '/capell-migration-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $file = $directory . '/2026_12_23_235959_' . bin2hex(random_bytes(6)) . '.php';
    file_put_contents($file, '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void {} };');

    try {
        return Artisan::call('migrate', ['--path' => $directory, '--realpath' => true, '--force' => true, ...($connection === null ? [] : ['--database' => $connection])]);
    } finally {
        unlink($file);
        rmdir($directory);
    }
}

it('leaves the notifications table of an application Capell is embedded in alone', function (): void {
    config(['capell.install.mode' => InstallMode::Embedded->value]);
    createLaravelNotificationsTable();
    $before = notificationDataColumn();

    expect(StoreNotificationDataAsJsonAction::run())->toBeFalse()
        ->and(notificationDataColumn())->toBe($before);
})->skip(keepsNewTables(...), 'A table made here would stay.');

it('ends a migration of a connection Capell does not know as it would without Capell', function (): void {
    Exceptions::fake();
    DB::extend('unknown', static fn (array $config): SQLiteConnection => new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', $config));
    config(['database.connections.unknown' => ['driver' => 'unknown', 'database' => ':memory:', 'prefix' => '']]);

    expect(migrateSomething('unknown'))->toBe(0);

    // The same when it is the application's own connection.
    $default = config('database.default');
    config(['database.default' => 'unknown']);

    try {
        expect(StoreNotificationDataAsJsonAction::run())->toBeFalse();
    } finally {
        config(['database.default' => $default]);
    }

    Exceptions::assertNothingReported();
});

it('stores notification data as JSON after migrations on PostgreSQL only', function (string $data, bool $isJson): void {
    Exceptions::fake();
    createLaravelNotificationsTable();
    DB::table('notifications')->insert(['id' => '0197a7f0-0000-7000-8000-000000000001', 'type' => 'alert', 'notifiable_type' => 'user', 'notifiable_id' => 1, 'data' => $data]);
    $before = notificationDataColumn();

    Event::dispatch(new MigrationsEnded('up', ['pretend' => true]));
    expect(notificationDataColumn())->toBe($before);

    // A deploy can migrate more than once. What it could not change is logged once.
    expect(migrateSomething())->toBe(0)
        ->and(migrateSomething())->toBe(0)
        ->and(notificationDataColumn())->toBe(onPostgresql() && $isJson ? [...$before, 'type_name' => 'json'] : $before)
        ->and(DB::table('notifications')->value('data'))->toBe($data);

    Exceptions::assertReportedCount(onPostgresql() && ! $isJson ? 1 : 0);
})->with([
    'notifications' => ['{"format":"filament"}', true],
    'data that is not JSON is left alone' => ['not json', false],
])->skip(keepsNewTables(...), 'A table made here would stay.');

it('leaves MySQL and MariaDB alone', function (): void {
    expect(StoreNotificationDataAsJsonAction::run())->toBeFalse();
})->skip(fn (): bool => ! keepsNewTables(), 'The other databases are covered with a table.');

it('leaves a notifications table that is not the one Laravel makes alone', function (): void {
    Schema::create('notifications', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->text('data')->nullable();
    });
    $before = notificationDataColumn();

    expect(migrateSomething())->toBe(0)
        ->and(notificationDataColumn())->toBe($before);
})->skip(keepsNewTables(...), 'A table made here would stay.');

it('keeps whether notification data may be empty and what it starts as', function (): void {
    createLaravelNotificationsTable(static fn (Blueprint $table) => $table->text('data')->nullable()->default('{"format":"own"}'));

    expect(StoreNotificationDataAsJsonAction::run())->toBeTrue()
        ->and(notificationDataColumn())->toMatchArray(['type_name' => 'json', 'nullable' => true]);

    DB::table('notifications')->insert(['id' => '0197a7f0-0000-7000-8000-000000000001', 'type' => 'alert', 'notifiable_type' => 'user', 'notifiable_id' => 1]);

    expect(DB::table('notifications')->value('data'))->toBe('{"format":"own"}');
})->skip(fn (): bool => ! onPostgresql(), 'Only PostgreSQL changes the column.');

it('leaves notification data that starts as something other than JSON alone', function (): void {
    Exceptions::fake();
    createLaravelNotificationsTable(static fn (Blueprint $table) => $table->text('data')->default('none'));
    $before = notificationDataColumn();

    expect(StoreNotificationDataAsJsonAction::run())->toBeFalse()
        ->and(notificationDataColumn())->toBe($before);
})->skip(fn (): bool => ! onPostgresql(), 'Only PostgreSQL changes the column.');

/** Runs the callback with a second connection to this database, which has a schema and notifications table of its own. */
function withOtherPostgresqlSchema(Closure $callback): void
{
    $schema = 'other_' . bin2hex(random_bytes(6));
    config(['database.connections.other' => [...DB::connection()->getConfig(), 'name' => 'other', 'search_path' => $schema]]);
    $other = DB::connection('other');
    $other->statement('CREATE SCHEMA ' . $schema);

    try {
        createLaravelNotificationsTable(connection: 'other');
        DB::beginTransaction();
        $callback($other, $schema);
    } finally {
        // Lets go of what this connection still holds of the schema, or dropping it would wait for ever.
        DB::rollBack();

        while ($other->transactionLevel() > 0) {
            $other->rollBack();
        }

        $other->statement("SET lock_timeout = '10s'");
        $other->statement('DROP SCHEMA ' . $schema . ' CASCADE');
        DB::purge('other');
    }
}

it('leaves the notifications table on a connection that is not its own alone', function (): void {
    withOtherPostgresqlSchema(function (): void {
        expect(migrateSomething('other'))->toBe(0)
            ->and(notificationDataColumn('other')['type_name'])->toBe('text');
    });
})->skip(fn (): bool => ! onPostgresql(), 'Only PostgreSQL changes the column.');

it('gives up on a notifications table that stays busy, says so once and lets the migration end', function (): void {
    Exceptions::fake();

    withOtherPostgresqlSchema(function (Connection $other, string $schema): void {
        $other->beginTransaction();
        $other->statement('LOCK TABLE notifications IN ACCESS SHARE MODE');
        DB::statement('SET LOCAL search_path TO ' . $schema . ', public');
        // Without a limit of its own the change would wait for ever, so the test ends it with a different error.
        DB::statement("SET LOCAL statement_timeout = '20s'");
        $timeout = DB::scalar("SELECT current_setting('lock_timeout')");

        expect(migrateSomething())->toBe(0)
            ->and(migrateSomething())->toBe(0)
            ->and(notificationDataColumn()['type_name'])->toBe('text')
            ->and(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe($timeout);
    });

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => str_contains((string) $exception->getPrevious()?->getMessage(), 'lock timeout'));
})->skip(fn (): bool => ! onPostgresql(), 'Only PostgreSQL changes the column.');

it('goes on with a rebuild after the note about a clearing cannot be written', function (): void {
    Exceptions::fake();
    $clearings = resolve(UnfinishedClearings::class);
    expect($clearings->expect(DB::getDefaultConnection()))->toBeString();

    // `migrate:fresh` takes the table away in a process that has already seen it.
    Schema::drop(TableName::resolve(WithdrawPublicReadProjectionsAction::TABLE));

    expect($clearings->expect(DB::getDefaultConnection()))->toBeNull()
        ->and(DB::scalar('SELECT 1'))->toBe(1);
    Exceptions::assertReportedCount(1);
})->skip(fn (): bool => ! onPostgresql(), 'Only PostgreSQL refuses the rest of a transaction after an error.');

it('looks at the notifications after a migration on the direct connection beside a pooled one', function (string $suffix, int $times): void {
    $looked = 0;
    app()->bind(StoreNotificationDataAsJsonAction::class, function () use (&$looked): StoreNotificationDataAsJsonAction {
        $looked++;

        return new StoreNotificationDataAsJsonAction;
    });
    $migrator = resolve('migrator');
    $before = $migrator->getConnection();

    try {
        // Only the name counts, so no second connection is opened. The application starts as "testing" here.
        new ReflectionProperty($migrator, 'connection')->setValue($migrator, 'testing' . $suffix);
        event(new MigrationsEnded('up'));
    } finally {
        new ReflectionProperty($migrator, 'connection')->setValue($migrator, $before);
    }

    expect($looked)->toBe($times);
})->with([
    'direct' => ['::direct', 1],
    'the ordinary one' => ['', 1],
    'another one' => ['_other', 0],
])->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'The other databases start under another name.');
