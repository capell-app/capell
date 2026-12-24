<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('mariadb');

/**
 * One page is saved twice at the same moment, through the real form. The editing lock keeps other people out, but not
 * the same person with the page open in a second window. It needs a second process whose save is committed, so SQLite
 * cannot run it. Declared only in phpunit.mariadb.xml; it throws, never skips, away from the disposable database.
 */
it('says that a page was not saved when it was saved in another window at the same moment', function (): void {
    throw_unless(
        DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
    throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start another process.');

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    // Both windows need rows that are committed, which the test's own transaction would keep locked.
    DB::rollBack();
    $previous = DB::getDefaultConnection();
    // The one for tests takes the save's own transaction for the test's, and runs what waits for a commit at once.
    $name = 'db.transactions';
    app()->instance($name, new DatabaseTransactionsManager);
    config()->set('database.connections.same_page_one', config('database.connections.' . $previous));
    config()->set('database.connections.same_page_two', config('database.connections.' . $previous));
    DB::setDefaultConnection('same_page_one');

    try {
        Role::findOrCreate('super_admin');
        $person = test()->actingAsAdmin()->authenticatedUser()->getKey();
        $page = Page::factory()->createOne(['name' => 'Before']);
        Translation::factory()->translatable($page)->slug('same-page')->createOne(['language_id' => $page->site->language_id]);
        $id = $page->getKey();
        $form = Livewire::test(EditPage::class, ['record' => $id])->fillForm(['name' => 'Mine']);
        $hasLooked = false;
        $isSavedElsewhere = false;

        // The form first looks whether somebody saved the page since it was opened, and then starts its save.
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$hasLooked): void {
            $hasLooked = $hasLooked || str_contains($query->sql, 'stored_events');
        });
        Event::listen(TransactionBeginning::class, static function () use (&$hasLooked, &$isSavedElsewhere, $id, $person): void {
            if (! $hasLooked || $isSavedElsewhere) {
                return;
            }

            $isSavedElsewhere = true;
            // From this read on, this save sees the page as it was before the other window's save.
            Page::query()->whereKey($id)->value('name');
            $process = pcntl_fork();

            if ($process === 0) {
                DB::setDefaultConnection('same_page_two');
                resolve(PermissionRegistrar::class)->forgetCachedPermissions();
                auth()->setUser(User::query()->whereKey($person)->sole());

                try {
                    Livewire::test(EditPage::class, ['record' => $id])->fillForm(['name' => 'Other window'])->call('save');
                } finally {
                    // Ending normally would close the first process's connection.
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }

            pcntl_waitpid($process, $status);
        });

        $form->call('save')->assertOk()->assertSet('data.name', 'Mine')->assertNoRedirect();

        $mailbox = resolve(NotificationMailbox::class);
        $mailbox->flush();

        expect($isSavedElsewhere)->toBeTrue()
            ->and(array_column($mailbox->pull(), 'title'))->toBe([__('capell-admin::message.save_stopped')])
            ->and(Page::query()->findOrFail($id)->name)->toBe('Other window')
            ->and(EloquentStoredEvent::query()->where('aggregate_uuid', $page->getAttribute('uuid'))->count())->toBe(1)
            ->and(DB::transactionLevel())->toBe(0);

        // The words were kept, so saving once more is all it takes, and the page's history holds both versions.
        $form->call('save')->assertHasNoFormErrors();

        expect(Page::query()->findOrFail($id)->name)->toBe('Mine')
            ->and(EloquentStoredEvent::query()->where('aggregate_uuid', $page->getAttribute('uuid'))->count())->toBe(2);
    } finally {
        // What this test committed must not reach the next one.
        RefreshDatabaseState::$migrated = false;
        DB::setDefaultConnection($previous);
        DB::purge('same_page_one');
        DB::purge('same_page_two');
    }
});
