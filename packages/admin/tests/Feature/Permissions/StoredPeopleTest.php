<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Permissions;

use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Support\Diagnostics\Checks\StoredPeopleCheck;
use Capell\Admin\Support\Permissions\RowsUnderEarlierUserName;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Actions\Upgrade\RenameStoredPeopleAction;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\StoredPeopleColumns;
use Capell\Core\Support\Permissions\StoredPeopleLimits;
use Capell\Core\Support\Permissions\StoredPeopleTable;
use Capell\Core\Support\Upgrade\RenameStoredPeopleUpgradeTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** An earlier release stored people as "User". An upgrade changes that in Capell's own tables only. */
final class StoredPeopleTest extends HostPanelTestCase
{
    private const string SUBSCRIPTIONS = 'capell_admin_notification_subscriptions';

    /** @return Iterator<string, array{array<string, mixed>, bool}> */
    public static function limits(): Iterator
    {
        yield 'blocked' => [['blocked_at' => '2026-02-01 10:00:00'], true];
        yield 'no replies by email' => [['reply_notifications_disabled_at' => '2026-02-01 10:00:00'], true];
        yield 'switched off' => [['is_active' => false], true];
        yield 'opted out' => [['opted_out' => true], true];
        yield 'suspended' => [['status' => 'suspended'], true];
        yield 'trusted' => [['trusted_at' => '2026-02-01 10:00:00'], false];
        yield 'another status' => [['status' => 'invited'], false];
    }

    public function test_every_table_of_capells_that_can_name_a_person_is_known(): void
    {
        $known = array_map(static fn (array $column): string => $column['table'] . '.' . $column['type'], StoredPeopleColumns::ofCapell());
        $applications = StoredPeopleColumns::ofTheApplication();
        $missing = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (array_keys(StoredPeopleColumns::in(DB::connection(), $table)) as $column) {
                if (! in_array($table . '.' . $column, $known, true) && ! in_array($column, $applications[$table] ?? [], true)) {
                    $missing[] = $table . '.' . $column;
                }
            }
        }

        $this->assertContains('capell_role_assignments.assignable_type', $known);
        $this->assertContains(self::SUBSCRIPTIONS . '.user_type', $known);
        $this->assertSame([], $missing, 'An upgrade does not look here for people stored under the earlier name.');
        $this->assertSame([], array_values(array_filter($known, static fn (string $column): bool => array_key_exists(strtok($column, '.') ?: '', $applications))));
    }

    public function test_an_upgrade_stores_people_under_the_name_in_use_and_leaves_the_applications_tables_alone(): void
    {
        $person = $this->withHostRole('admin');
        DB::table('model_has_roles')->update(['model_type' => 'User']);
        $applications = $this->hostRoleTables();
        $site = Site::factory()->createOne();
        $this->storeRole('User', $person, $site);
        // More than are changed at a time.
        DB::table(self::SUBSCRIPTIONS)->insert(array_map(fn (int $number): array => $this->subscription('User', $person, 'group-' . $number), range(1, 501)));
        $before = $this->capellRows();

        $lines = implode(' ', RenameStoredPeopleAction::run(dryRun: true)->lines(dryRun: true));
        $this->assertStringContainsString(self::SUBSCRIPTIONS . '.user_type (501)', $lines);
        $this->assertStringContainsString('capell_role_assignments.assignable_type (1)', $lines);
        $this->assertSame($before, $this->capellRows());
        $this->assertSame(0, Artisan::call('capell:upgrade', ['--dry-run' => true]));
        $this->assertStringContainsString(self::SUBSCRIPTIONS . '.user_type (501)', Artisan::output());
        $this->assertUnchanged($before);

        $context = new UpgradeContext([], [], []);
        $tasks = array_filter(iterator_to_array($this->app->tagged('capell.upgrade-tasks')), static fn (object $task): bool => $task instanceof RenameStoredPeopleUpgradeTask);
        $this->assertCount(1, $tasks);
        $this->assertTrue(array_values($tasks)[0]->run($context));
        $this->assertStringContainsString(self::SUBSCRIPTIONS . '.user_type (501)', implode(' ', $context->takeNotes()));
        $after = $this->capellRows();
        $this->assertSame(str_replace('"User"', json_encode(HostMember::class, JSON_THROW_ON_ERROR), $before), $after);

        $this->assertSame([], RenameStoredPeopleAction::run()->rows);
        $this->assertSame($after, $this->capellRows());
        $this->assertSame($applications, $this->hostRoleTables());
        $this->assertSame(['model_has_roles.model_type' => 1], RowsUnderEarlierUserName::counts());
    }

    public function test_a_record_there_under_both_names_keeps_the_older_rows_content(): void
    {
        [$one, $other] = [$this->member(), $this->member()];
        $table = DB::table(self::SUBSCRIPTIONS);
        $table->clone()->insert([
            [...$this->subscription('User', $one, 'news'), 'subscribed' => false, 'created_at' => '2026-01-01 10:00:00'],
            [...$this->subscription(HostMember::class, $one, 'news'), 'created_at' => '2026-02-01 10:00:00'],
            [...$this->subscription('User', $other, 'news'), 'created_at' => '2026-03-01 10:00:00'],
            [...$this->subscription(HostMember::class, $other, 'news'), 'subscribed' => false, 'created_at' => '2026-02-01 10:00:00'],
            $this->subscription('User', $other, 'comments'),
        ]);

        $this->assertSame([self::SUBSCRIPTIONS . '.user_type' => 2], RenameStoredPeopleAction::run(dryRun: true)->doubles);
        $report = RenameStoredPeopleAction::run();

        $this->assertSame([self::SUBSCRIPTIONS . '.user_type' => 3], $report->rows);
        $this->assertSame([self::SUBSCRIPTIONS . '.user_type' => 2], $report->doubles);
        $this->assertCount(2, $report->lines(dryRun: false));
        $this->assertSame(3, $table->clone()->where('user_type', HostMember::class)->count());
        $this->assertSame(3, $table->clone()->count());

        foreach (['2026-01-01 10:00:00' => $one, '2026-02-01 10:00:00' => $other] as $made => $person) {
            $kept = (array) $table->clone()->where('user_id', $person->getKey())->where('group_key', 'news')->sole();
            $this->assertSame([$made, false], [$kept['created_at'], (bool) $kept['subscribed']]);
        }
    }

    public function test_an_opt_out_on_either_row_is_kept(): void
    {
        $table = DB::table(self::SUBSCRIPTIONS);

        foreach ([['User', HostMember::class], [HostMember::class, 'User']] as [$olderName, $newerName]) {
            foreach ([[true, false], [false, true], [true, true]] as [$older, $newer]) {
                $person = $this->member();
                $table->clone()->insert([
                    [...$this->subscription($olderName, $person, 'news'), 'subscribed' => $older, 'created_at' => '2026-01-01 10:00:00'],
                    [...$this->subscription($newerName, $person, 'news'), 'subscribed' => $newer, 'created_at' => '2026-02-01 10:00:00'],
                ]);
                RenameStoredPeopleAction::run();

                $kept = (array) $table->clone()->where('user_id', $person->getKey())->sole();
                $this->assertSame([HostMember::class, '2026-01-01 10:00:00', $older && $newer], [$kept['user_type'], $kept['created_at'], (bool) $kept['subscribed']]);
            }
        }
    }

    /** @param  array<string, mixed>  $dropped */
    #[DataProvider('limits')]
    public function test_a_block_or_a_suspension_on_the_newer_row_is_kept(array $dropped, bool $carried): void
    {
        Schema::create('acme_people', function (Blueprint $table): void {
            $table->id();
            $table->string('user_type');
            $table->unsignedBigInteger('user_id');
            $table->string('name')->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->timestamp('reply_notifications_disabled_at')->nullable();
            $table->timestamp('trusted_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('opted_out')->default(false);
            $table->string('status')->default('active');
            $table->unique(['user_type', 'user_id']);
        });
        $column = array_key_first($dropped);

        try {
            foreach ([['User', HostMember::class], [HostMember::class, 'User']] as [$older, $newer]) {
                DB::table('acme_people')->delete();
                DB::table('acme_people')->insert(['user_type' => $older, 'user_id' => 5, 'name' => 'Older']);
                $before = (array) DB::table('acme_people')->sole();
                DB::table('acme_people')->insert(['user_type' => $newer, 'user_id' => 5, 'name' => 'Newer', ...$dropped]);
                $row = (array) DB::table('acme_people')->where('user_type', 'User')->sole();

                $this->assertTrue(DB::transaction(fn (): bool => new StoredPeopleTable(DB::connection(), 'acme_people')->change($row, 'user_type', HostMember::class)));

                $kept = (array) DB::table('acme_people')->sole();
                $this->assertSame([HostMember::class, 'Older'], [$kept['user_type'], $kept['name']]);
                $this->assertEquals($carried ? $dropped[$column] : $before[$column], $kept[$column]);
            }
        } finally {
            // MySQL and MariaDB do not take a new table back with the rest of the test.
            Schema::drop('acme_people');
        }
    }

    /** The customer portal keeps which emails somebody wants in one encrypted column. */
    public function test_a_no_among_stored_preferences_is_kept(): void
    {
        $plain = static fn (array $choices): string => json_encode($choices, JSON_THROW_ON_ERROR);
        $encrypted = static fn (array $choices): string => Crypt::encryptString($plain($choices));
        $dropped = ['email_updates' => false, 'newsletter' => true];

        foreach ([[$encrypted, Crypt::decryptString(...)], [$plain, static fn (string $stored): string => $stored]] as [$store, $read]) {
            foreach ([
                [$store(['email_updates' => true, 'language' => 'de']), ['email_updates' => false, 'language' => 'de']],
                [$store([]), ['email_updates' => false]],
                [null, ['email_updates' => false]],
            ] as [$kept, $expected]) {
                $carried = StoredPeopleLimits::carriedOver(['preferences' => $store($dropped)], ['preferences' => $kept])['preferences'] ?? null;

                $this->assertIsString($carried);
                $this->assertSame($expected, json_decode($read($carried), true));
            }

            // Nothing to write: the same "no" is there already, only a "yes" goes, or the kept value cannot be read.
            $this->assertSame([], StoredPeopleLimits::carriedOver(['preferences' => $store($dropped)], ['preferences' => $store(['email_updates' => false])]));
            $this->assertSame([], StoredPeopleLimits::carriedOver(['preferences' => $store(['newsletter' => true])], ['preferences' => $store([])]));
            $this->assertSame([], StoredPeopleLimits::carriedOver(['preferences' => $store($dropped)], ['preferences' => 'unreadable']));
        }
    }

    /** The columns and the unique rule are those of the customer portal's accounts, and so is the way the choices are stored. */
    public function test_a_no_in_the_encrypted_column_of_an_account_is_kept(): void
    {
        Schema::create('acme_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->nullableMorphs('owner');
            $table->longText('preferences')->nullable();
            $table->string('status')->default('active');
            $table->unique(['site_id', 'owner_type', 'owner_id']);
        });
        $account = new class extends Model
        {
            /** @use HasFactory<Factory<static>> */
            use HasFactory;

            public $timestamps = false;

            protected $table = 'acme_accounts';

            protected $guarded = [];

            /** @var array<string, string> */
            protected $casts = ['preferences' => 'encrypted:array'];
        };

        try {
            foreach ([['User', HostMember::class], [HostMember::class, 'User']] as [$older, $newer]) {
                $account->newQuery()->delete();
                $account->newQuery()->create(['site_id' => 1, 'owner_type' => $older, 'owner_id' => 5, 'preferences' => ['email_updates' => true, 'language' => 'de']]);
                $account->newQuery()->create(['site_id' => 1, 'owner_type' => $newer, 'owner_id' => 5, 'preferences' => ['email_updates' => false, 'language' => 'en']]);
                $row = (array) DB::table('acme_accounts')->where('owner_type', 'User')->sole();

                $this->assertStringNotContainsString('email_updates', (string) $row['preferences']);
                $this->assertTrue(DB::transaction(fn (): bool => new StoredPeopleTable(DB::connection(), 'acme_accounts')->change($row, 'owner_type', HostMember::class)));

                $kept = $account->newQuery()->sole();
                $this->assertSame(HostMember::class, $kept->getAttribute('owner_type'));
                $this->assertSame(['email_updates' => false, 'language' => 'de'], $kept->getAttribute('preferences'));
                $this->assertStringNotContainsString('email_updates', (string) DB::table('acme_accounts')->value('preferences'));
            }
        } finally {
            Schema::drop('acme_accounts');
        }
    }

    public function test_each_round_goes_on_after_the_last_row_of_the_one_before(): void
    {
        $person = $this->member();

        foreach (array_chunk(range(1, 1200), 300) as $numbers) {
            DB::table(self::SUBSCRIPTIONS)->insert(array_map(fn (int $number): array => $this->subscription('User', $person, 'group-' . $number), $numbers));
        }

        $keys = DB::table(self::SUBSCRIPTIONS)->orderBy('id')->pluck('id');
        $rounds = [];
        DB::listen(static function (QueryExecuted $query) use (&$rounds): void {
            if (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'limit 500') && str_contains($query->sql, self::SUBSCRIPTIONS)) {
                $rounds[] = array_values(array_filter($query->bindings, is_int(...)));
            }
        });

        $this->assertSame(1200, RenameStoredPeopleAction::run()->rows[self::SUBSCRIPTIONS . '.user_type']);
        $this->assertSame([[], [$keys[499]], [$keys[999]], [$keys[1199]]], $rounds);
        $this->assertSame(1200, DB::table(self::SUBSCRIPTIONS)->where('user_type', HostMember::class)->count());
    }

    /** Several thousand rows, a third of them there twice, and a run that stops half way. */
    public function test_a_run_that_stops_half_way_is_finished_by_the_next_and_a_third_changes_nothing(): void
    {
        $person = $this->member();
        $row = fn (string $type, int $number, bool $subscribed, string $made): array => [
            ...$this->subscription($type, $person, sprintf('group-%05d', $number)), 'subscribed' => $subscribed, 'created_at' => $made,
        ];
        $rows = [];
        $expected = [];

        foreach (range(1, 4000) as $number) {
            $older = $number % 2 === 0;
            $rows[] = $row('User', $number, $older, '2026-01-01 10:00:00');
            $newer = $number % 5 !== 0;

            if ($number % 3 === 0) {
                $rows[] = $row(HostMember::class, $number, $newer, '2026-02-01 10:00:00');
            }

            $expected[sprintf('group-%05d', $number)] = $older && ($number % 3 !== 0 || $newer);
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table(self::SUBSCRIPTIONS)->insert($chunk);
        }

        $rounds = 0;
        DB::listen(static function (QueryExecuted $query) use (&$rounds): void {
            throw_if(str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'limit 500') && ++$rounds === 4, RuntimeException::class, 'The server went away.');
        });

        try {
            RenameStoredPeopleAction::run();
            $this->fail('The first run was not stopped.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('The server went away.', $runtimeException->getMessage());
        }

        // Three rounds of 500 are done, and nothing of the fourth.
        $this->assertSame(2500, DB::table(self::SUBSCRIPTIONS)->where('user_type', 'User')->count());
        $this->assertSame([self::SUBSCRIPTIONS . '.user_type' => 2500], RenameStoredPeopleAction::run()->rows);

        $stored = DB::table(self::SUBSCRIPTIONS)->orderBy('group_key')->get(['user_type', 'group_key', 'subscribed', 'created_at']);
        $this->assertSame($expected, $stored->mapWithKeys(static fn (object $kept): array => [$kept->group_key => (bool) $kept->subscribed])->all());
        $this->assertSame([HostMember::class], $stored->pluck('user_type')->unique()->all());
        $this->assertSame(['2026-01-01 10:00:00'], $stored->pluck('created_at')->unique()->all());

        $before = $this->capellRows();
        $this->assertSame([], RenameStoredPeopleAction::run()->rows);
        $this->assertUnchanged($before);
    }

    public function test_the_doctor_names_what_an_extension_stored_while_it_was_left_out(): void
    {
        $check = resolve(StoredPeopleCheck::class);
        $this->assertContains(StoredPeopleCheck::class, array_map(get_class(...), iterator_to_array($this->app->tagged(DoctorCheck::TAG))));
        $this->assertSame(0, $check->check()->evidence['warning_count']);

        DB::table(self::SUBSCRIPTIONS)->insert([$this->subscription('User', $this->member(), 'news'), $this->subscription(HostMember::class, $this->member(), 'news')]);
        $result = $check->check();

        $this->assertTrue($result->passed);
        $this->assertSame(1, $result->evidence['warning_count']);
        $this->assertStringContainsString(self::SUBSCRIPTIONS . '.user_type (1)', $result->message);
        $this->assertStringContainsString('capell:upgrade', $result->message);

        RenameStoredPeopleAction::run();
        $this->assertStringNotContainsString(self::SUBSCRIPTIONS, $check->check()->message);

        DB::table(self::SUBSCRIPTIONS)->update(['user_type' => 'User']);
        config(['capell.install.mode' => 'standalone']);
        $this->assertStringNotContainsString(self::SUBSCRIPTIONS, $check->check()->message);
    }

    /** MySQL and MariaDB take "user" and "User" for the same word. */
    public function test_an_application_with_a_short_name_of_its_own_is_left_alone(): void
    {
        Relation::morphMap(['user' => HostMember::class], merge: false);
        HostUserType::keepReadable();
        $person = $this->withHostRole('admin');
        DB::table('model_has_roles')->update(['model_type' => 'user']);
        $this->storeRole('user', $person, Site::factory()->createOne());
        DB::table(self::SUBSCRIPTIONS)->insert($this->subscription('user', $person, 'news'));
        $before = [$this->hostRoleTables(), $this->capellRows()];

        $this->assertSame('user', HostUserType::nameInUse());
        $this->assertNull(RowsUnderEarlierUserName::notice());
        $this->assertSame([], RenameStoredPeopleAction::run(dryRun: true)->rows);
        $this->assertSame([], RenameStoredPeopleAction::run()->rows);
        $this->assertSame($before, [$this->hostRoleTables(), $this->capellRows()]);

        DB::table('model_has_roles')->update(['model_type' => 'User']);
        $this->assertStringContainsString('to "user"', (string) RowsUnderEarlierUserName::notice());
    }

    public function test_nothing_is_looked_for_where_the_name_was_never_changed(): void
    {
        DB::table(self::SUBSCRIPTIONS)->insert($this->subscription('User', $this->member(), 'news'));
        $before = $this->capellRows();

        // The application's own choice.
        Relation::morphMap(['User' => HostMember::class], merge: false);
        RenameStoredPeopleAction::run();
        $this->assertUnchanged($before);

        // Another model of the application's has the name.
        Relation::morphMap(['User' => Site::class], merge: false);
        RenameStoredPeopleAction::run();
        $this->assertUnchanged($before);

        Relation::morphMap([], merge: false);
        config(['capell.install.mode' => 'standalone']);
        RenameStoredPeopleAction::run();
        $this->assertUnchanged($before);
    }

    public function test_the_doctor_names_files_and_activity_of_the_applications_people_too(): void
    {
        $person = $this->member();
        DB::table('activity_log')->insert(['description' => 'signed in', 'causer_type' => 'User', 'causer_id' => $person->getKey(), 'subject_type' => 'User', 'subject_id' => $person->getKey()]);

        $this->assertEquals(['activity_log.causer_type' => 1, 'activity_log.subject_type' => 1], RowsUnderEarlierUserName::counts());
        $this->assertArrayHasKey('media', StoredPeopleColumns::ofTheApplication());
    }

    /** @return array<string, mixed> */
    private function subscription(string $type, HostMember $person, string $group): array
    {
        return ['user_type' => $type, 'user_id' => $person->getKey(), 'group_key' => $group, 'subscribed' => true, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00'];
    }

    private function storeRole(string $type, HostMember $person, Site $site): void
    {
        DB::table('capell_role_assignments')->insert(['assignable_type' => $type, 'assignable_id' => (string) $person->getKey(), 'template' => 'author', 'site_id' => $site->getKey()]);
    }

    private function assertUnchanged(string $before): void
    {
        $this->assertSame($before, $this->capellRows());
    }

    private function capellRows(): string
    {
        return json_encode([DB::table('capell_role_assignments')->orderBy('id')->get(), DB::table(self::SUBSCRIPTIONS)->orderBy('id')->get()], JSON_THROW_ON_ERROR);
    }
}
