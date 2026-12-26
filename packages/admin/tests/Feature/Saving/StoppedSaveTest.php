<?php

declare(strict_types=1);

use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Layouts\Pages\CreateLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Settings\CoreSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Filament\Pages\SettingsPage as FilamentSettingsPage;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Finder\Finder;

uses(CreatesAdminUser::class);

const DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';
const LOCK_WAIT = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction';

beforeEach(function (): void {
    Permission::findOrCreate('View:SettingsPage');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    Sleep::fake();
    $this->attempts = 0;
});

/** The database stops the save after everything in it was written, this many times. */
function stopSaves(int $times, string $message = DEADLOCK): void
{
    Event::listen([RecordSaved::class, SettingsSaved::class], static function () use ($times, $message): void {
        test()->attempts++;

        throw_if(test()->attempts <= $times, stoppedByDatabase($message));
    });
}

function stoppedByDatabase(string $message = DEADLOCK): QueryException
{
    return new QueryException('mysql', 'update `cache` set `value` = ?', [], new PDOException($message));
}

/** @return list<string> */
function toldToPerson(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'title'));
}

/** @return list<string> */
function idsToldToPerson(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'id'));
}

/** @return array{Testable, string, Closure(): mixed} The form with new words in it, where they are, and what is saved. */
function editedForm(string $form): array
{
    return match ($form) {
        'page' => (static function (): array {
            $page = Page::factory()->withTranslations()->createOne(['name' => 'Before']);

            return [
                Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->fillForm(['name' => 'After']),
                'data.name',
                static fn (): string => $page->fresh()->name,
            ];
        })(),
        'site' => (static function (): array {
            $site = Site::factory()->hasSiteDomains()->createOne(['name' => 'Before']);

            return [
                Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->fillForm(['name' => 'After']),
                'data.name',
                static fn (): string => $site->fresh()->name,
            ];
        })(),
        'layout' => (static function (): array {
            $layout = Layout::factory()->createOne(['name' => 'Before']);

            return [
                Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->fillForm(['name' => 'After']),
                'data.name',
                static fn (): string => $layout->fresh()->name,
            ];
        })(),
        'media' => (static function (): array {
            $media = Media::factory()->model(Site::factory()->createOne())->createOne(['name' => 'Before']);

            return [
                Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])->fillForm(['name' => 'After']),
                'data.name',
                static fn (): string => $media->fresh()->name,
            ];
        })(),
        'settings' => (static function (): array {
            $settings = resolve(CoreSettings::class);
            $settings->allowed_remote_image_domains = ['Before'];
            $settings->save();

            app()->forgetInstance(CoreSettings::class);

            return [
                Livewire::test(SettingsPage::class)->fillForm(['core' => ['allowed_remote_image_domains' => ['After']]]),
                'data.core.allowed_remote_image_domains.0',
                static fn (): mixed => decodedSettingPayload('core', 'allowed_remote_image_domains')[0],
            ];
        })(),
        default => throw new InvalidArgumentException($form),
    };
}

it('saves again by itself after a save the database stopped', function (string $form): void {
    [$edited, , $saved] = editedForm($form);
    stopSaves(times: 2);

    $edited->call('save')->assertHasNoFormErrors();

    expect($saved())->toBe('After')
        ->and($this->attempts)->toBeGreaterThanOrEqual(3)
        ->and(toldToPerson())->toHaveCount(1)
        ->not->toContain(__('capell-admin::message.save_stopped'));
    Sleep::assertSleptTimes(2);
})->with(['page', 'site', 'layout', 'media', 'settings']);

it('undoes everything and says so, with the words still in the form', function (string $form): void {
    Exceptions::fake();
    [$edited, $words, $saved] = editedForm($form);
    stopSaves(times: 99);

    $edited->call('save')->assertOk()->assertSet($words, 'After')->assertNoRedirect();

    expect($saved())->toBe('Before')
        ->and($this->attempts)->toBe(3)
        ->and(DB::transactionLevel())->toBe(1)
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_stopped')]);
    Exceptions::assertReportedCount(1);
})->with(['page', 'site', 'layout', 'media', 'settings']);

it('saves the words that were kept when the person saves again, and takes "Not saved" away then', function (string $form): void {
    [$edited, , $saved] = editedForm($form);
    stopSaves(times: 3);

    $edited->call('save')->assertNotDispatched('close-notification');
    expect($saved())->toBe('Before');
    [$told] = idsToldToPerson();

    $edited->call('save')->assertHasNoFormErrors()->assertDispatched('close-notification', id: $told);
    expect($saved())->toBe('After');
})->with(['page', 'site', 'layout', 'media', 'settings']);

it('says "Not saved" with a message of its own each time, so a closed one never hides the next', function (string $form): void {
    Exceptions::fake();
    [$edited] = editedForm($form);
    stopSaves(times: 99);

    $edited->call('save');
    [$first] = idsToldToPerson();
    $edited->call('save')->assertDispatched('close-notification', id: $first);
    [$second] = idsToldToPerson();

    expect($second)->not->toBe($first);
    $edited->assertSet('notSavedMessages', ['save-stopped' => $second]);
})->with(['page', 'site', 'layout', 'media', 'settings']);

it('does not make the person wait a second time for rows that stay locked', function (): void {
    [$edited, , $saved] = editedForm('page');
    stopSaves(times: 99, message: LOCK_WAIT);

    $edited->call('save')->assertSet('data.name', 'After');

    expect($this->attempts)->toBe(1)
        ->and($saved())->toBe('Before')
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_stopped')]);
});

it('does not save by itself over a page that was saved elsewhere since the form was opened', function (): void {
    [$edited, , $saved] = editedForm('page');
    // Nobody is signed in for it, as for a scheduled job: a person's own newer save refuses this one before it starts.
    $person = test()->authenticatedUser();
    auth()->logout();
    $edited->instance()->record->fresh()->update(['name' => 'Other window']);
    test()->actingAs($person);
    stopSaves(times: 1);

    $edited->call('save')->assertOk()->assertSet('data.name', 'After')->assertNoRedirect();

    expect($this->attempts)->toBe(1)
        ->and($saved())->toBe('Other window')
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_stopped')]);
});

/** @return array{Testable, Page|Site|Layout, string} The form with a photo just added to it, its record, and where the photo is. */
function formWithNewPhoto(string $form): array
{
    Storage::fake('public');
    $photo = UploadedFile::fake()->image('garden.jpg', 40, 30);
    [$page, $record, $state, $place] = match ($form) {
        'page' => [EditPage::class, Page::factory()->withTranslations()->createOne(['name' => 'Before']), ['meta.image_source.type' => 'media'], 'image'],
        'site' => [EditSite::class, Site::factory()->hasSiteDomains()->createOne(['name' => 'Before']), [], 'meta.image'],
        'layout' => [EditLayout::class, Layout::factory()->createOne(['name' => 'Before']), [], 'admin.image'],
        default => throw new InvalidArgumentException($form),
    };

    return [
        Livewire::test($page, ['record' => $record->getRouteKey()])->fillForm(['name' => 'After', ...$state, $place => [$photo]]),
        $record,
        'data.' . $place,
    ];
}

/** @return list<string> What the forms left among the uploads, without Livewire's own notes about them. */
function waitingUploads(): array
{
    return array_values(array_filter(
        FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::path()),
        static fn (string $path): bool => ! str_ends_with($path, '.json'),
    ));
}

/** @return list<string> What the forms stored. A theme's preview is made by the server and belongs to no form. */
function storedFiles(): array
{
    return array_values(array_filter(Storage::disk('public')->allFiles(), static fn (string $path): bool => ! str_starts_with($path, 'theme-previews/')));
}

it('keeps a new photo when the save is done again', function (string $form): void {
    [$edited, $record] = formWithNewPhoto($form);
    stopSaves(times: 1);

    $edited->call('save')->assertHasNoFormErrors();

    $photo = Media::query()->sole();
    $originals = array_filter(storedFiles(), static fn (string $path): bool => basename($path) === $photo->file_name);

    expect($this->attempts)->toBeGreaterThanOrEqual(2)
        ->and($record->refresh()->name)->toBe('After')
        ->and($photo->model_id)->toBe($record->getKey())
        ->and($originals)->toHaveCount(1)
        ->and(waitingUploads())->toBe([]);
})->with(['page', 'site', 'layout']);

it('keeps a new photo in the form when the page is not saved, and leaves no copy of it', function (string $form): void {
    Exceptions::fake();
    [$edited, $record, $place] = formWithNewPhoto($form);
    stopSaves(times: 3);

    $edited->call('save')->assertOk();

    expect(toldToPerson())->toBe([__('capell-admin::message.save_stopped')])
        ->and(array_values($edited->get($place))[0])->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and(array_values($edited->get($place))[0]->exists())->toBeTrue()
        ->and(waitingUploads())->toHaveCount(1)
        ->and(storedFiles())->toBe([]);

    $edited->call('save')->assertHasNoFormErrors();

    expect(Media::query()->sole()->model_id)->toBe($record->getKey())
        ->and(waitingUploads())->toBe([]);
})->with(['page', 'site', 'layout']);

it('keeps a file that is stored by its path, and leaves no copy of it', function (): void {
    Exceptions::fake();
    Storage::fake('public');
    $site = Site::factory()->hasSiteDomains()->createOne();
    $edited = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->fillForm(['meta.favicon' => UploadedFile::fake()->image('favicon.png', 32, 32)]);
    stopSaves(times: 3);

    $edited->call('save')->assertOk();

    expect(storedFiles())->toBe([])
        ->and(waitingUploads())->toHaveCount(1);

    $edited->call('save')->assertHasNoFormErrors();

    expect(storedFiles())->toBe([data_get($site->fresh()->meta, 'favicon')])
        ->and(waitingUploads())->toBe([]);
});

it('does not save by itself over what somebody else saved during the pause', function (string $form): void {
    [$edited, $words, $saved] = editedForm($form);
    stopSaves(times: 1);
    Sleep::whenFakingSleep(static function () use ($form, $edited): void {
        if ($form === 'settings') {
            $settings = resolve(CoreSettings::class);
            $settings->allowed_remote_image_domains = ['Theirs'];
            $settings->save();
            app()->forgetInstance(CoreSettings::class);
        } else {
            $edited->instance()->record->newQueryWithoutScopes()->toBase()->where('id', $edited->instance()->record->getKey())->update(['name' => 'Theirs']);
        }
    });

    $edited->call('save')->assertOk()->assertSet($words, 'After')->assertNoRedirect();

    expect($saved())->toBe('Theirs')
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_stopped')]);
})->with(['page', 'site', 'layout', 'media', 'settings']);

/** Does the work once, when the next save has looked at the page and has just started its transaction. */
function afterTheFirstLook(Closure $work): void
{
    $isDone = false;
    Event::listen(TransactionBeginning::class, static function () use (&$isDone, $work): void {
        if (! $isDone) {
            $isDone = true;
            $work();
        }
    });
}

it('saves a page whose place numbers changed because another page was added or moved', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Before']);
    $edited = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->fillForm(['name' => 'After']);
    $hasMoved = false;
    afterTheFirstLook(static function () use ($page, &$hasMoved): void {
        $hasMoved = DB::table('pages')->where('id', $page->getKey())->update(['_lft' => DB::raw('_lft + 2'), '_rgt' => DB::raw('_rgt + 2')]) === 1;
    });

    $edited->call('save')->assertHasNoFormErrors();

    expect($hasMoved)->toBeTrue()
        ->and($page->fresh()->name)->toBe('After')
        ->and(toldToPerson())->not->toContain(__('capell-admin::message.save_stopped'));
});

it('does not schedule older words over a draft that was saved a moment ago', function (): void {
    Exceptions::fake();
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Before', 'visible_from' => now()->addCentury(), 'visible_until' => null]);
    $edited = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->fillForm(['name' => 'After']);
    afterTheFirstLook(static function () use ($page): void {
        DB::table('pages')->where('id', $page->getKey())->update(['name' => 'Theirs']);
    });

    $edited->callAction('schedulePublish', ['publish_at' => now()->addDays(2)->startOfMinute()->toDateTimeString()]);

    expect(toldToPerson())->toBe([__('capell-admin::message.save_stopped')])
        ->and($page->fresh()->name)->not->toBe('After')
        ->and($page->fresh()->visible_from->greaterThan(now()->addYear()))->toBeTrue();
});

it('does not take half a copy for the photo when the disk is full', function (): void {
    [$edited, $record] = formWithNewPhoto('page');
    $uploads = FileUploadConfiguration::storage();
    // The disk is full halfway through the copy.
    Storage::set(FileUploadConfiguration::disk(), new class($uploads->getDriver(), $uploads->getAdapter(), $uploads->getConfig()) extends LocalFilesystemAdapter
    {
        public function copy($from, $to): bool
        {
            $this->put($to, substr((string) $this->get($from), 0, 300));

            return false;
        }
    });
    stopSaves(times: 1);

    $edited->call('save')->assertHasFormErrors(['image']);

    expect($record->refresh()->name)->toBe('Before')
        ->and(Media::query()->count())->toBe(0)
        ->and(storedFiles())->toBe([])
        ->and(array_sum(array_map(static fn (string $path): int => $uploads->size($path), waitingUploads())))->toBe(0);
});

it('takes its turn in the page tree before it locks the page, and only for a page that moves', function (bool $moves): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Before']);
    $parent = Page::factory()->site($page->site)->withTranslations()->createOne();
    $edited = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'After', ...($moves ? ['parent_id' => $parent->getKey()] : [])]);
    $queries = [];
    $isSaving = false;
    Event::listen(TransactionBeginning::class, static function () use (&$isSaving): void {
        $isSaving = true;
    });
    DB::listen(static function (QueryExecuted $query) use (&$queries, &$isSaving): void {
        if ($isSaving) {
            $queries[] = $query->sql;
        }
    });

    $edited->call('save')->assertHasNoFormErrors();

    $turn = array_find_key($queries, static fn (string $sql): bool => str_contains($sql, 'site_domain_claim_locks'));
    $row = array_find_key($queries, static fn (string $sql): bool => str_contains($sql, 'from ' . DB::getQueryGrammar()->wrapTable('pages')));

    expect($page->fresh()->name)->toBe('After')
        ->and($moves ? $turn < $row : $turn === null)->toBeTrue()
        ->and($page->fresh()->parent_id)->toBe($moves ? $parent->getKey() : null);
})->with(['moves' => true, 'stays' => false]);

it('creates one record, not two, when a stopped create is done again', function (): void {
    stopSaves(times: 1);

    Livewire::test(CreateLayout::class)
        ->fillForm(['name' => 'Only once', 'key' => 'only-once'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Layout::query()->where('name', 'Only once')->count())->toBe(1);
});

it('never saves again what is saved, and does not call it unsaved', function (): void {
    Exceptions::fake();
    [$edited, , $saved] = editedForm('layout');
    Event::listen(RecordSaved::class, function (): void {
        $this->attempts++;
        DB::afterCommit(static fn () => throw stoppedByDatabase());
    });

    $edited->call('save')->assertHasNoFormErrors();

    expect($saved())->toBe('After')
        ->and($this->attempts)->toBe(1)
        ->and(toldToPerson())->not->toContain(__('capell-admin::message.save_stopped'))->toHaveCount(1);
    Exceptions::assertReportedCount(1);
});

it('undoes every step of a save that publishes too', function (): void {
    [$edited] = editedForm('page');
    $page = $edited->instance()->record;
    $title = $page->translation->title;
    Translation::saved(static function (): void {
        test()->attempts++;
    });
    stopSaves(times: 99);

    $edited->call('saveAndPublish')->assertSet('data.name', 'After');

    expect($page->fresh()->name)->toBe('Before')
        ->and($page->fresh()->translation->title)->toBe($title)
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_stopped')]);
});

it('asks to check a form that saves step by step, and keeps its words too', function (): void {
    Exceptions::fake();
    $user = test()->authenticatedUser();
    stopSaves(times: 99);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['name' => 'After'])
        ->call('save')
        ->assertOk()
        ->assertSet('data.name', 'After');

    expect($this->attempts)->toBe(1)
        ->and(toldToPerson())->toBe([__('capell-admin::message.save_may_be_incomplete')]);
    Exceptions::assertReportedCount(1);
});

it('leaves every other failure alone', function (): void {
    [$edited, , $saved] = editedForm('page');
    Event::listen(RecordSaved::class, function (): never {
        $this->attempts++;

        throw new RuntimeException('Something else');
    });

    expect(fn () => $edited->call('save'))->toThrow(RuntimeException::class, 'Something else')
        ->and($saved())->toBe('Before')
        ->and($this->attempts)->toBe(1);
});

it('has every form that visitors depend on save all or nothing', function (): void {
    // People and roles are on no public page, and the permission cache is cleared inside their save.
    $stepByStep = [CreateRole::class, EditRole::class, EditUser::class];
    $forms = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 3) . '/src/Filament') as $file) {
        $class = 'Capell\\Admin\\Filament\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (class_exists($class) && array_any([EditRecord::class, CreateRecord::class, FilamentSettingsPage::class], static fn (string $form): bool => is_subclass_of($class, $form))) {
            $forms[$class] = in_array(SavesAllOrNothing::class, class_uses_recursive($class), true);
        }
    }

    expect($forms)->not->toBeEmpty()
        ->and(array_keys(array_filter($forms, static fn (bool $allOrNothing): bool => ! $allOrNothing)))->toEqualCanonicalizing($stepByStep);
});
