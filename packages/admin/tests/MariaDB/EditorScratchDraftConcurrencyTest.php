<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Support\Pages\PageCreationRecovery;
use Capell\Admin\Tests\Fixtures\Publishing\HeldDraftPart;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(CreatesAdminUser::class)->group('mariadb');

/**
 * These proofs need separately committed connections, so SQLite cannot run them.
 * They are declared only in phpunit.mariadb.xml and fail loudly, rather than skip,
 * when pointed at anything but the disposable concurrency database.
 */
function requireEditorRaceDatabase(): void
{
    throw_unless(
        DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
}

it('serialises editor scratch saves behind the agent page lock', function (): void {
    requireEditorRaceDatabase();

    // Trigger test migrations before switching to separately committed connections.
    DB::connection()->getSchemaBuilder()->hasTable('pages');
    $previous = DB::getDefaultConnection();
    $config = config('database.connections.' . $previous);
    config()->set('database.connections.recovery_writer', $config);
    config()->set('database.connections.recovery_agent', $config);
    DB::setDefaultConnection('recovery_writer');
    $agent = DB::connection('recovery_agent');
    try {
        $user = test()->actingAsUser()->authenticatedUser();
        Gate::before(static fn (): bool => true);
        $page = Page::factory()->withTranslations()->createOne();
        // The save re-reads the page through the editor's site access, so the editor needs its site.
        $user->assignedSiteIds = collect([(int) $page->site_id]);
        $context = 'page-editor:' . Str::uuid();
        $input = new PageEditorScratchDraftInputData($page, $user, app()->getLocale(), ['name' => 'Concurrent'], $context);
        DB::connection()->statement('SET SESSION innodb_lock_wait_timeout=1');
        $agent->beginTransaction();
        $agent->table('pages')->where('id', $page->id)->lockForUpdate()->first();
        expect(fn (): mixed => SavePageEditorScratchDraftAction::run($input))->toThrow(QueryException::class)
            ->and(EditorScratchDraft::query()->forEditor($user, $page, app()->getLocale(), $context)->exists())->toBeFalse();
        $agent->rollBack();
        expect(SavePageEditorScratchDraftAction::run($input)->wasSaved())->toBeTrue()
            ->and(EditorScratchDraft::query()->forEditor($user, $page, app()->getLocale(), $context)->sole()->payload)->toBe(['name' => 'Concurrent']);
    } finally {
        if ($agent->transactionLevel() > 0) {
            $agent->rollBack();
        }

        DB::setDefaultConnection($previous);
        DB::purge('recovery_writer');
        DB::purge('recovery_agent');
    }
});

it('serialises first-page recovery writes behind the site deletion lock', function (bool $deleteSite): void {
    requireEditorRaceDatabase();

    DB::connection()->getSchemaBuilder()->hasTable('sites');
    $previous = DB::getDefaultConnection();
    $config = config('database.connections.' . $previous);
    config()->set('database.connections.recovery_site_writer', $config);
    config()->set('database.connections.recovery_site_deleter', $config);
    DB::setDefaultConnection('recovery_site_writer');
    $deleter = DB::connection('recovery_site_deleter');
    try {
        $user = test()->actingAsUser()->authenticatedUser();
        Gate::before(static fn (): bool => true);
        $site = Site::factory()->createOne();
        $user->assignedSiteIds = collect([(int) $site->id]);
        $context = 'page-create:' . Str::uuid();
        DB::connection()->statement('SET SESSION innodb_lock_wait_timeout=1');
        $deleter->beginTransaction();
        $deleter->table('sites')->where('id', $site->id)->lockForUpdate()->first();
        $store = resolve(PageCreationRecovery::class);
        expect(fn () => $store->save($user, $site->id, 'en', $context, null, ['name' => 'New']))->toThrow(QueryException::class)
            ->and(EditorScratchDraft::query()->where('context', $context)->exists())->toBeFalse();
        if ($deleteSite) {
            $deleter->table('sites')->where('id', $site->id)->delete();
            $deleter->commit();
            expect($store->save($user, $site->id, 'en', $context, null, ['name' => 'New']))->toBeNull()
                ->and(EditorScratchDraft::query()->where('context', $context)->exists())->toBeFalse();
        } else {
            $deleter->rollBack();
            expect($store->save($user, $site->id, 'en', $context, null, ['name' => 'New']))->not->toBeNull()
                ->and(EditorScratchDraft::query()->where('context', $context)->sole()->payload)->toBe(['name' => 'New']);
        }
    } finally {
        if ($deleter->transactionLevel() > 0) {
            $deleter->rollBack();
        }

        DB::setDefaultConnection($previous);
        DB::purge('recovery_site_writer');
        DB::purge('recovery_site_deleter');
    }
})->with([false, true]);

/** Runs the test on two connections of its own, outside any transaction of the suite. */
function onTwoConnections(Closure $test): void
{
    requireEditorRaceDatabase();

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    $previous = DB::getDefaultConnection();
    config()->set('database.connections.draft_first', config('database.connections.' . $previous));
    config()->set('database.connections.draft_second', config('database.connections.' . $previous));
    DB::setDefaultConnection('draft_first');

    try {
        Gate::before(static fn (): bool => true);
        $user = test()->actingAsUser()->authenticatedUser();
        $page = Page::factory()->withTranslations()->createOne(['name' => 'Live', 'visible_from' => now()->subDay()]);
        $user->assignedSiteIds = collect([(int) $page->site_id]);
        $test($page, $user);
    } finally {
        foreach (['draft_first', 'draft_second'] as $connection) {
            DB::connection($connection)->rollBack(0);
        }

        DB::table('page_drafts')->delete();
        DB::setDefaultConnection($previous);
        DB::purge('draft_first');
        DB::purge('draft_second');
    }
}

it('sees a colleague’s newer draft of a page even when this save began reading before it', function (): void {
    onTwoConnections(function (Page $page, User $user): void {
        $opened = SavePageDraftAction::run($page, $user, ['form' => ['name' => 'Opened']], null);

        // The database shows a transaction everything as it was at its first read. MariaDB from 11.6.2 on refuses to lock
        // what somebody changed since, and ends the transaction; work that is tried again then meets the newer draft.
        $afterItRead = static function (Closure $colleague, Closure $work): mixed {
            $saved = false;

            return DB::transaction(static function () use ($colleague, $work, &$saved): mixed {
                PageDraft::query()->count();

                if (! $saved) {
                    DB::setDefaultConnection('draft_second');
                    $colleague();
                    DB::setDefaultConnection('draft_first');
                    $saved = true;
                }

                return $work();
            }, 2);
        };

        $colleagueSaves = static fn (string $name, string $revision): Closure => static fn (): mixed => SavePageDraftAction::run($page->fresh(), $user, ['form' => ['name' => $name]], $revision);
        $save = static fn (): mixed => SavePageDraftAction::run($page, $user, ['form' => ['name' => 'Older']], $opened->revision);

        expect(fn (): mixed => $afterItRead($colleagueSaves('Newer', $opened->revision), $save))->toThrow(PageDraftSavedMeanwhileException::class);

        $newer = PageDraft::query()->sole();
        $publish = static fn (): mixed => PublishPageDraftAction::run($page, $user, $newer->revision);

        expect($newer->parts)->toBe(['form' => ['name' => 'Newer']])
            ->and(fn (): mixed => $afterItRead($colleagueSaves('Newest', $newer->revision), $publish))->toThrow(PageDraftSavedMeanwhileException::class)
            ->and(PageDraft::of($page)?->parts)->toBe(['form' => ['name' => 'Newest']]);
    });
});

it('makes a second save of a draft wait for the first', function (): void {
    onTwoConnections(function (Page $page, User $user): void {
        $second = DB::connection('draft_second');
        $second->beginTransaction();
        $second->table('pages')->where('id', $page->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');

        expect(fn (): mixed => SavePageDraftAction::run($page, $user, ['form' => ['name' => 'Mine']], null))->toThrow(QueryException::class)
            ->and(PageDraft::query()->count())->toBe(0);
        $second->rollBack();

        expect(SavePageDraftAction::run($page, $user, ['form' => ['name' => 'Mine']], null)?->parts)->toBe(['form' => ['name' => 'Mine']]);
    });
});

it('publishes the whole draft once when the database stops the first try', function (): void {
    onTwoConnections(function (Page $page, User $user): void {
        $tries = 0;
        $part = new HeldDraftPart('name', static function () use (&$tries): void {
            throw_if(++$tries === 1, DeadlockException::class, 'Deadlock found when trying to get lock');
        });
        app()->instance('test.draft.name', $part);
        app()->tag(['test.draft.name'], PageDraftPart::TAG);

        $draft = SavePageDraftAction::run($page, $user, ['name' => ['from' => 'Live', 'to' => 'Drafted']], null);

        PublishPageDraftAction::run($page, $user, $draft->revision);

        expect($tries)->toBe(2)
            ->and($page->refresh()->name)->toBe('Drafted')
            ->and(PageDraft::query()->count())->toBe(0)
            ->and(DB::table('stored_events')->where('aggregate_uuid', $page->uuid)->count())->toBe(2);
    });
});
