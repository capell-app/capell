<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Permissions;

use Acme\HostPanel\Models\HostMember;
use Capell\Admin\Support\Permissions\RowsUnderEarlierUserName;
use Capell\Admin\Tests\Support\HostPanelTestCase;
use Capell\Core\Actions\Upgrade\RenameStoredPeopleAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\StoredPeopleColumns;
use Capell\Core\Support\Upgrade\RenameStoredPeopleUpgradeTask;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An earlier release stored people as "User". An upgrade changes that in Capell's own tables only. */
final class StoredPeopleTest extends HostPanelTestCase
{
    private const string SUBSCRIPTIONS = 'capell_admin_notification_subscriptions';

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
