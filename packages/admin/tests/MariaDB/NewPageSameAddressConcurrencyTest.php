<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('mariadb');

/**
 * Two people make a page with the same title, give two pages the same address, or go back to an earlier version whose
 * address a new page takes, at the same moment. It needs a second process whose page is committed, so SQLite cannot run
 * it. Declared only in phpunit.mariadb.xml; it throws, never skips, away from the disposable database.
 * It runs on PostgreSQL too, with DB_CONNECTION=pgsql.
 */
beforeEach(function (): void {
    throw_unless(
        in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true) && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
    throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start another process.');

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    // Both people need rows that are committed, which the test's own transaction would hide.
    DB::rollBack();
    $this->previous = DB::getDefaultConnection();
    // The one for tests takes the action's own transaction for the test's, and runs what waits for a commit at once.
    $name = 'db.transactions';
    app()->instance($name, new DatabaseTransactionsManager);
    config()->set('database.connections.new_page_one', config('database.connections.' . $this->previous));
    config()->set('database.connections.new_page_two', config('database.connections.' . $this->previous));
    DB::setDefaultConnection('new_page_one');

    Role::findOrCreate('super_admin');
    $this->person = test()->actingAsAdmin()->authenticatedUser()->getKey();
    Blueprint::factory()->page()->default()->createOne();
    $this->site = Site::factory()->withTranslations()->createOne(['default' => true]);
    Layout::factory()->default()->createOne();
    $this->told = sys_get_temp_dir() . '/new-page-told-' . bin2hex(random_bytes(6));
});

afterEach(function (): void {
    // What this test committed must not reach the next one.
    RefreshDatabaseState::$migrated = false;
    DB::setDefaultConnection($this->previous);
    DB::purge('new_page_one');
    DB::purge('new_page_two');
    array_map(unlink(...), glob($this->told . '*') ?: []);
});

/** Another person makes the page in a process of their own, which writes down what that person was told. Returns its id. */
function makePageAsSomebodyElse(string $title, int $person, string $told): int
{
    $process = pcntl_fork();

    if ($process === 0) {
        DB::setDefaultConnection('new_page_two');

        try {
            resolve(PermissionRegistrar::class)->forgetCachedPermissions();
            auth()->setUser(User::query()->whereKey($person)->sole());
            resolve(NotificationMailbox::class)->flush();
            Livewire::test(ListPages::class)->callAction('create', ['name' => $title]);
            file_put_contents($told . '.part', json_encode(toldOnNewPage(), JSON_THROW_ON_ERROR));
            rename($told . '.part', $told);
        } finally {
            // Ending normally would close the first process's connection.
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    return $process;
}

/** @return list<string> */
function toldOnNewPage(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'title'));
}

/** Four seconds, or less when the other person was told how it ended. */
function giveTimeToFinish(string $told): void
{
    for ($waited = 0; ! is_file($told) && $waited < 400; $waited++) {
        time_nanosleep(0, 10_000_000);
        clearstatcache();
    }
}

/** Gives the page another address, as saving it with a new slug does. */
function movePageTo(Page $page, string $slug): void
{
    $page->translations()->sole()->update(['meta' => ['slug' => $slug]]);
    SetupPageUrlsAction::run($page);
}

/** Runs the work once, right after the first person's change has read anything: from then on it sees the older state. */
function afterTheFirstReadOfAChange(Closure $work): void
{
    $isDone = false;

    Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$isDone, $work): void {
        $readsRows = str_starts_with($query->sql, 'select') && str_contains($query->sql, ' from ') && ! str_contains($query->sql, 'for update');

        if ($isDone || ! $readsRows || $query->connectionName !== 'new_page_one' || $query->connection->transactionLevel() === 0) {
            return;
        }

        $isDone = true;
        $work();
    });
}

/** Runs the work once, as soon as the first person's change has asked whether an address is free, and so holds it. */
function onceAnAddressIsHeld(Closure $work): void
{
    $isDone = false;

    Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$isDone, $work): void {
        if ($isDone || $query->connectionName !== 'new_page_one' || ! str_contains($query->sql, 'page_urls') || ! str_contains($query->sql, 'for update')) {
            return;
        }

        $isDone = true;
        $work();
    });
}

/**
 * A page that stood at /about in the returned version, and stands under another page now. Nobody holds /about.
 *
 * @return array{Page, int}
 */
function pageMovedAwayFromAbout(Site $site): array
{
    $page = Page::factory()->site($site)->createOne(['name' => 'Company']);
    Translation::factory()->translatable($page)->slug('about')->createOne(['language_id' => $site->language_id]);
    SetupPageUrlsAction::run($page);
    $page->load(['translations', 'pageUrls'])->save();
    $version = resolve(RollbackService::class)->currentVersion($page->uuid);

    $parent = Page::factory()->site($site)->createOne(['name' => 'Services']);
    Translation::factory()->translatable($parent)->slug('services')->createOne(['language_id' => $site->language_id]);
    SetupPageUrlsAction::run($parent);
    $page->forceFill(['parent_id' => $parent->getKey()])->save();
    // The redirect that the move left behind would keep the address for this page.
    PageUrl::query()->where('url', '/about')->forceDelete();
    $page->load(['translations', 'pageUrls'])->save();

    return [$page, $version];
}

/** @return list<int> the pages that answer at an address of the site */
function pagesAtAddress(Site $site, string $address): array
{
    return array_values(DB::connection('new_page_two')->table('page_urls')
        ->where(['site_id' => $site->getKey(), 'url' => $address, 'status' => true])
        ->whereNull('deleted_at')
        ->pluck('pageable_id')
        ->all());
}

it('makes one page and tells the other person when two people make it at the same moment', function (): void {
    $form = Livewire::test(ListPages::class);
    resolve(NotificationMailbox::class)->flush();
    $told = $this->told;
    $person = $this->person;
    $other = null;
    afterTheFirstReadOfAChange(static function () use (&$other, $person, $told): void {
        $other = makePageAsSomebodyElse('About', $person, $told);

        // The other person's page is saved by then, or that person waits for this one.
        giveTimeToFinish($told);
    });

    $form->callAction('create', ['name' => 'About']);
    expect($other)->toBeInt();
    pcntl_waitpid((int) $other, $status);

    $messages = [...toldOnNewPage(), ...json_decode((string) file_get_contents($told), true, flags: JSON_THROW_ON_ERROR)];
    expect(pagesAtAddress($this->site, '/about'))->toHaveCount(1)
        ->and(Page::query()->where('name', 'About')->count())->toBe(1)
        ->and($messages)->toEqualCanonicalizing([
            __('capell-admin::message.page_created', ['title' => 'About']),
            __('capell-admin::message.quick_create_page_failed'),
        ])
        ->and(DB::transactionLevel())->toBe(0);
});

it('does not give an address away twice when it was taken after a longer change began', function (): void {
    $person = $this->person;
    $told = $this->told;
    $own = Page::factory()->site($this->site)->createOne();
    $isRefused = false;
    afterTheFirstReadOfAChange(static function () use ($person, $told): void {
        pcntl_waitpid(makePageAsSomebodyElse('About', $person, $told), $status);
    });

    try {
        DB::transaction(function () use ($own): void {
            Page::query()->count();
            PageUrl::query()->create([
                'site_id' => $this->site->getKey(),
                'language_id' => $this->site->language_id,
                'pageable_type' => $own->getMorphClass(),
                'pageable_id' => $own->getKey(),
                'url' => '/about',
                'status' => true,
            ]);
        });
    } catch (PageUrlCollisionException|QueryException) {
        // A newer MariaDB stops the whole change itself, because it began before the other page was saved.
        $isRefused = true;
    }

    expect(pagesAtAddress($this->site, '/about'))->toHaveCount(1)
        ->and(in_array($own->getKey(), pagesAtAddress($this->site, '/about'), true))->toBeFalse()
        ->and($isRefused)->toBeTrue();
});

it('gives a free address to one page when two pages are moved to it at the same moment', function (): void {
    [$first, $second] = array_map(function (string $slug): Page {
        $page = Page::factory()->site($this->site)->createOne();
        Translation::factory()->translatable($page)->slug($slug)->createOne(['language_id' => $this->site->language_id]);
        SetupPageUrlsAction::run($page);

        return $page;
    }, ['first', 'second']);
    $told = $this->told;
    $other = 0;

    DB::transaction(static function () use ($first, $second, $told, &$other): void {
        movePageTo($first, 'shared');
        $other = pcntl_fork();

        if ($other === 0) {
            DB::setDefaultConnection('new_page_two');

            try {
                DB::transaction(static fn () => movePageTo(Page::query()->whereKey($second->getKey())->sole(), 'shared'));
                file_put_contents($told, 'moved');
            } catch (PageUrlCollisionException|PDOException) {
                // A newer MariaDB stops the change itself, which Laravel reports as a deadlock inside a transaction.
                file_put_contents($told, 'refused');
            } finally {
                // Ending normally would close the first process's connection.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        // The other page is moved by then, or that change waits for this one.
        giveTimeToFinish($told);
    });
    pcntl_waitpid($other, $status);

    expect(pagesAtAddress($this->site, '/shared'))->toBe([$first->getKey()])
        ->and(pagesAtAddress($this->site, '/second'))->toBe([$second->getKey()])
        ->and(file_get_contents($told))->toBe('refused');
});

it('puts a page back at its place while somebody makes a new page at the same address', function (): void {
    [$page, $version] = pageMovedAwayFromAbout($this->site);
    $told = $this->told;
    $person = $this->person;
    $other = 0;
    onceAnAddressIsHeld(static function () use (&$other, $person, $told): void {
        $other = makePageAsSomebodyElse('About', $person, $told);

        // The new page needs what this restore holds, so it waits until the restore is committed.
        giveTimeToFinish($told);
    });

    ApplyRollbackAction::run(Page::query()->findOrFail($page->getKey()), $version, acceptPartial: true, restoreAddress: true);
    expect($other)->toBeGreaterThan(0);
    pcntl_waitpid($other, $status);

    expect(Page::query()->findOrFail($page->getKey())->parent_id)->toBeNull()
        ->and(pagesAtAddress($this->site, '/about'))->toBe([$page->getKey()])
        ->and(is_file($told) ? json_decode((string) file_get_contents($told), true) : null)->toBe([__('capell-admin::message.quick_create_page_failed')]);
});

it('makes a new page while somebody goes back to a version at the same address, and refuses that version', function (): void {
    [$page, $version] = pageMovedAwayFromAbout($this->site);
    $parentId = $page->parent_id;
    $form = Livewire::test(ListPages::class);
    resolve(NotificationMailbox::class)->flush();
    $told = $this->told;
    $other = 0;
    afterTheFirstReadOfAChange(static function () use (&$other, $page, $version, $told): void {
        $other = pcntl_fork();

        if ($other === 0) {
            DB::setDefaultConnection('new_page_two');

            try {
                ApplyRollbackAction::run(Page::query()->findOrFail($page->getKey()), $version, acceptPartial: true, restoreAddress: true);
                file_put_contents($told, 'restored');
            } catch (RollbackBlocked) {
                file_put_contents($told, 'refused');
            } catch (Throwable $throwable) {
                file_put_contents($told, $throwable->getMessage());
            } finally {
                // Ending normally would close the first process's connection.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        // The restore needs what this new page holds, so it waits until the page is committed.
        giveTimeToFinish($told);
    });

    $form->callAction('create', ['name' => 'About']);
    expect($other)->toBeGreaterThan(0);
    pcntl_waitpid($other, $status);

    expect(toldOnNewPage())->toBe([__('capell-admin::message.page_created', ['title' => 'About'])])
        ->and(file_get_contents($told))->toBe('refused')
        ->and(pagesAtAddress($this->site, '/about'))->toBe([Page::query()->where('name', 'About')->sole()->getKey()])
        ->and(Page::query()->findOrFail($page->getKey())->parent_id)->toBe($parentId);
});
