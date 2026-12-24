<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Tests\Fixtures\StagedCopies;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('media');

    foreach (['pages', 'translations'] as $table) {
        Schema::hasColumn($table, 'workspace_id')
            || Schema::table($table, fn (TableBlueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
    }

    // MySQL ends the test's transaction when a column is added.
    DB::getPdo()->inTransaction() || DB::getPdo()->beginTransaction();
    test()->actingAsAdmin();

    // A copy's own addresses are Publishing Studio's work; here both rows would claim the same one.
    PageUrl::flushEventListeners();

    $this->pageScopes = Page::getAllGlobalScopes();
    $inWorkspace = fn (Builder $query): Builder => $query->where($query->qualifyColumn('workspace_id'), StagedCopies::$workspace);
    Page::addGlobalScope('staged-copies', $inWorkspace);
    Translation::addGlobalScope('staged-copies', $inWorkspace);
    app()->instance('capell.workspace.page-draft-handler', new StagedCopies);
});

afterEach(function (): void {
    Page::setAllGlobalScopes($this->pageScopes);
    StagedCopies::$workspace = 0;
});

function pageToStage(ContentStructure $structure = ContentStructure::Html, mixed $content = '<p>Words</p>'): Page
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure($structure)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Live name', 'visible_from' => now()->subDay()]);
    Translation::factory()->language($language)->translatable($page)->state(['content' => $content])->create();

    return $page->refresh();
}

function openRecord(Page $record): Testable
{
    return Livewire::test(EditPage::class, ['record' => $record->getKey()])->assertSuccessful();
}

function storedName(Page $record): string
{
    return (string) Page::query()->withoutGlobalScopes()->whereKey($record->getKey())->sole()->name;
}

/** @return list<Notification> what the person is told, in order */
function notificationsShown(): array
{
    resolve(NotificationMailbox::class)->flush();
    $shown = new Notifications;
    $shown->mount();
    $shown->pullNotifications();

    return array_values($shown->notifications->all());
}

/** @return list<mixed> */
function titlesShown(): array
{
    return array_map(fn (Notification $notification): mixed => $notification->getTitle(), notificationsShown());
}

/** Stages the form one way or the other. A package that notices the refusal stops there. */
/** What the editor reads to decide whether words were refused, or are asked about, for a test that fails to say so. */
function whatDecidesTheQuestion(Page $page, Testable ...$editors): string
{
    $facts = [
        'versions' => StoredEvent::query()->toBase()->where('aggregate_uuid', $page->uuid)->orderBy('aggregate_version')
            ->get(['aggregate_version', 'meta_data'])->map(fn (object $event): array => (array) $event)->all(),
        'rows' => DB::table('pages')->where('uuid', $page->uuid)->orderBy('id')->get(['id', 'workspace_id', 'name', 'updated_by'])->map(fn (object $row): array => (array) $row)->all(),
        'drafts' => EditorScratchDraft::query()->withoutGlobalScopes()->orderBy('id')->get()->map(fn (EditorScratchDraft $draft): array => [
            ...$draft->only(['user_id', 'record_id', 'site_id', 'locale', 'context']),
            'payload' => array_filter((array) $draft->payload, fn (int|string $key): bool => $key === 'name' || str_starts_with((string) $key, '_capell_'), ARRAY_FILTER_USE_KEY),
            'keys' => array_keys((array) $draft->payload),
        ])->all(),
        'locks' => ContentLock::query()->toBase()->get(['model_id', 'user_id'])->map(fn (object $lock): array => (array) $lock)->all(),
        'signedIn' => Auth::id(),
        'editors' => array_map(fn (Testable $editor): array => collect([
            'recordKeyOpen', 'workspaceOpen', 'pageVersionOpen', 'refusedByCopy', 'autosaveIsStale', 'notSavedBecauseOf', 'newerSaveBy', 'newerOwnSaveAt',
        ])->mapWithKeys(fn (string $property): array => [$property => $editor->get($property)])->all(), $editors),
    ];

    return 'The editor read: ' . json_encode($facts, JSON_THROW_ON_ERROR);
}

function stageOneWay(Testable $editor, string $way): void
{
    try {
        $way === 'submitPageForReview' ? $editor->callAction($way) : $editor->call($way, ['location' => 'new']);
    } catch (Halt) {
    }
}

/** Somebody who may edit the page but not publish it, with the button that Publishing Studio adds for them. */
function signInAuthorWhoSubmits(Page $page): void
{
    $names = Utils::getConfig()->permissions;
    $permissions = array_map(static fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $names->separator,
        subject: 'Page',
        case: $names->case,
    ), ['view_any', 'view', 'update']);

    foreach ([CapellPermission::PublishPage->name(), ...$permissions] as $permission) {
        Permission::findOrCreate($permission);
    }

    $author = test()->createUserWithPermission($permissions);
    $author->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($author);

    app()->instance('tests.submit-for-review', new class implements ResourceHeaderActionExtender
    {
        public function supports(string $pageClass): bool
        {
            return is_a($pageClass, EditPage::class, true);
        }

        /** @return list<Action> */
        public function actions(): array
        {
            return [Action::make('submitPageForReview')->action(fn (): Notification => Notification::make('sent')->success()->title('Sent for review')->send())];
        }
    });
    app()->tag(['tests.submit-for-review'], ResourceHeaderActionExtender::TAG);
}

it('stages the words of a page without versions, whose copy is newer than the form', function (): void {
    $this->travelTo(now()->subDay());
    $page = pageToStage();
    StoredEvent::query()->toBase()->delete();
    $this->travelBack();

    $editor = openRecord($page)->set('data.name', 'For the reviewer')
        ->call('saveAsDraftWithLocation', ['location' => 'new'])
        ->assertHasNoErrors()
        ->assertSet('newerOwnSaveAt', null);
    expect(storedName(StagedCopies::of($page)))->toBe('For the reviewer')
        ->and(storedName($page))->toBe('Live name');

    // What this tab staged is its own, so staging again is not refused for it.
    $this->travel(1)->minutes();
    $editor->set('data.name', 'For the reviewer, again')->call('saveAsDraftWithLocation', ['location' => 'new'])->assertSet('newerOwnSaveAt', null);
});

it('keeps the words when a package cannot stage them over a newer copy', function (): void {
    $page = pageToStage();
    $live = openRecord($page);
    openRecord(StagedCopies::of($page))->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();

    $live->set('data.name', 'From the live page');
    expect(fn (): Testable => $live->call('saveAsDraftWithLocation', ['location' => 'new']))->toThrow(Halt::class);

    expect(storedName(StagedCopies::of($page)))->toBe('Saved in the copy')
        ->and(EditorScratchDraft::query()->where('record_id', $page->getKey())->sole()->payload['name'])->toBe('From the live page');
});

it('keeps the words and says nothing was saved when a package does not notice the refusal', function (string $way, bool $isStillEdited): void {
    $page = pageToStage();
    $copy = StagedCopies::of($page);
    app()->instance('capell.workspace.page-draft-handler', new StagedCopies(noticesRefusal: false));
    $colleague = test()->createUserWithRole('super_admin', ['name' => 'Sam']);

    $way === 'submitPageForReview' && signInAuthorWhoSubmits($page);
    $live = openRecord($page);
    $person = Auth::user();
    test()->actingAs($colleague);
    openRecord($copy)->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    assert($person instanceof User);
    test()->actingAs($person);
    $isStillEdited || ContentLock::query()->delete();
    titlesShown();

    $live->set('data.name', 'From the live page');
    $way === 'submitPageForReview' ? $live->callAction($way) : $live->call($way, ['location' => 'new']);

    expect(EditorScratchDraft::query()->where('record_id', $page->getKey())->sole()->payload['name'])->toBe('From the live page')
        ->and(titlesShown())
        ->toBe([$isStillEdited ? __('capell-admin::message.content_lock_not_saved', ['name' => 'Sam']) : __('capell-admin::message.newer_save_blocked', ['name' => 'Sam'])])
        ->and(storedName($page))->toBe('Live name');

    $live->assertSet('data.name', 'From the live page')
        ->assertNoRedirect()
        ->assertNotDispatched('page-editor-save-acknowledged')
        ->assertNotDispatched('page-editor-saved');
})->with(['saveAsDraft', 'saveAsDraftWithLocation', 'submitPageForReview'])->with(['saved since' => false, 'being edited' => true]);

it('does not take a save of the staged copy for one of the page, or the other way round', function (): void {
    $page = pageToStage();
    $live = openRecord($page);
    $copy = openRecord(StagedCopies::of($page));

    $copy->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    $live->set('data.name', 'My live words');
    openRecord($page)->assertSet('autosaveIsStale', false)->assertSet('data.name', 'My live words');
    $live->call('saveAndPublish')->assertHasNoErrors()->assertSet('newerOwnSaveAt', null);

    expect(storedName($page))->toBe('My live words');

    $copy->set('data.name', 'Typed on in the copy')->call('save')->assertHasNoErrors()->assertSet('newerOwnSaveAt', null);
    expect(storedName(StagedCopies::of($page)))->toBe('Typed on in the copy');
});

it('saves a staged copy whose words were saved a second after the page itself', function (bool $hasVersions): void {
    $copy = StagedCopies::of(pageToStage());
    StoredEvent::query()->toBase()->delete();
    $hasVersions && RecordPageVersionAction::run($copy, PageVersionSource::Edit);
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Sam']));

    openRecord($copy)->set('data.name', 'Saved in the copy')->call('save')
        ->assertHasNoErrors()
        ->assertSet('newerSaveBy', null);

    expect(storedName($copy))->toBe('Saved in the copy');
})->with(['with versions' => true, 'without versions' => false]);

it('still notices when publishing a workspace changed the page, on the page and on the copy that took its place', function (): void {
    $page = pageToStage();
    $staged = StagedCopies::of($page);
    $live = openRecord($page);
    $copy = openRecord($staged);

    $page->forceFill(['workspace_id' => 7])->saveQuietly();
    $staged->forceFill(['workspace_id' => 0])->saveQuietly();
    RecordPageVersionAction::run($staged, PageVersionSource::Publish, 'Spring');

    foreach ([$live, $copy] as $editor) {
        $editor->set('data.name', 'Older words')->call('save')->assertSet('newerOwnSaveAt', fn (?string $time): bool => $time !== null);
    }
});

it('keeps the words and the block photo of a staged copy with "Keep mine"', function (): void {
    $page = pageToStage(ContentStructure::Blocks, [['type' => 'content', 'data' => ['content' => '<p>First</p>']]]);
    $copy = StagedCopies::of($page);
    $photos = function (Testable $editor): array {
        $translation = array_values($editor->get('data.translations'))[0];

        return array_values($translation['content'])[0]['data']['media'];
    };

    $editor = openRecord($copy);
    $translation = array_key_first($editor->get('data.translations'));
    $block = array_key_first($editor->get(sprintf('data.translations.%s.content', $translation)));
    $editor->set(sprintf('data.translations.%s.content.%s.data.media.%s', $translation, $block, Str::uuid()), UploadedFile::fake()->image('door.jpg', 40, 30))
        ->call('save')->assertHasNoErrors();

    $first = openRecord($copy);
    expect($photos($first))->toHaveCount(1);
    openRecord($copy)->set('data.name', 'From another tab')->call('save')->assertHasNoErrors();
    $first->set('data.name', 'Mine');

    $reopened = openRecord($copy)->assertSet('autosaveIsStale', true)->callAction('resolveStaleAutosave')
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', 'Mine');
    expect($photos($reopened))->toBe($photos($first));

    $reopened->call('save')->assertHasNoErrors();
    expect(storedName($copy))->toBe('Mine')
        ->and($photos(openRecord($copy)))->toBe($photos($first));
});

it('asks before words that a staged copy refused replace what a colleague saved in it', function (string $way, bool $isStillEdited, bool $noticesRefusal): void {
    $page = pageToStage();
    $copy = StagedCopies::of($page);
    app()->instance('capell.workspace.page-draft-handler', new StagedCopies($noticesRefusal));
    $colleague = test()->createUserWithRole('super_admin', ['name' => 'Sam']);

    $way === 'submitPageForReview' && signInAuthorWhoSubmits($page);
    $live = openRecord($page);
    $person = Auth::user();
    test()->actingAs($colleague);
    $theirs = openRecord($copy)->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    // A save can also stop with only a message, and then there is nothing to ask about.
    expect(storedName($copy))->toBe('Saved in the copy', implode(', ', titlesShown()) . ' ' . whatDecidesTheQuestion($page, $theirs, $live))
        ->and(RecordSaves::versionsAfter($copy, (int) $live->get('pageVersionOpen'))->count())->toBeGreaterThan(0, whatDecidesTheQuestion($page, $theirs, $live));
    assert($person instanceof User);
    test()->actingAs($person);
    $isStillEdited || ContentLock::query()->delete();

    $live->set('data.name', 'From the live page');

    try {
        stageOneWay($live, $way);
    } catch (QueryException $queryException) {
        // Words that are not refused go on into the copy, and the button's form does not fit in it.
        test()->fail($queryException->getMessage() . ' ' . whatDecidesTheQuestion($page, $live));
    }

    expect(storedName($copy))->toBe('Saved in the copy', whatDecidesTheQuestion($page, $live));
    ContentLock::query()->delete();

    $reloaded = openRecord($page);
    expect($reloaded->get('autosaveIsStale'))->toBeTrue(whatDecidesTheQuestion($page, $live, $reloaded));
    $reloaded->assertSet('defaultAction', 'resolveStaleAutosave');
    $way === 'submitPageForReview' ? $reloaded->assertActionDisabled($way) : stageOneWay($reloaded, $way);
    expect(storedName($copy))->toBe('Saved in the copy');

    $reloaded->mountAction('resolveStaleAutosave')->assertMountedActionModalSee('copy of this page that is waiting in a workspace');
    $reloaded->callMountedAction()->assertSet('autosaveIsStale', false)->assertSet('data.name', 'From the live page');
    $way === 'submitPageForReview' && $reloaded->assertActionEnabled($way);
    // These copies cannot take the form from the review button, which loaded the page's own translations first.
    stageOneWay($reloaded, $way === 'submitPageForReview' ? 'saveAsDraftWithLocation' : $way);
    expect(storedName($copy))->toBe('From the live page')
        ->and(storedName($page))->toBe('Live name');
})->with([
    'to a workspace' => ['saveAsDraft', false, false],
    'to a chosen workspace, still being edited' => ['saveAsDraftWithLocation', true, false],
    'for review' => ['submitPageForReview', false, false],
    'for review, with a package that notices' => ['submitPageForReview', true, true],
]);

it('goes on asking about the copy when the words are typed on after a reload', function (): void {
    $page = pageToStage();
    $copy = StagedCopies::of($page);
    $colleague = test()->createUserWithRole('super_admin', ['name' => 'Sam']);
    $person = Auth::user();
    $live = openRecord($page);
    test()->actingAs($colleague);
    $theirs = openRecord($copy);
    assert($person instanceof User);
    test()->actingAs($person);
    stageOneWay($live->set('data.name', 'From the live page'), 'saveAsDraftWithLocation');

    openRecord($page)->assertSet('autosaveIsStale', false)->assertSet('data.name', 'From the live page')
        ->set('data.name', 'Typed on')->call('autosave');
    test()->actingAs($colleague);
    $theirs->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    test()->actingAs($person);

    openRecord($page)->assertSet('autosaveIsStale', true);
});

it('opens the page the words are on from the message that a staged copy refused them', function (): void {
    $page = pageToStage();
    $live = openRecord($page);
    openRecord(StagedCopies::of($page))->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    titlesShown();

    stageOneWay($live->set('data.name', 'From the live page'), 'saveAsDraftWithLocation');

    $button = notificationsShown()[0]->getActions()[0];
    assert($button instanceof Action);
    expect($button->getUrl())->toBe(EditPage::getUrl(['record' => $page->getKey()]));
});

it('no longer offers restored words once a package has staged them', function (): void {
    $page = pageToStage();
    $older = openRecord($page);
    $newer = openRecord($page)->set('data.name', 'Newer words')->call('save')->assertHasNoErrors();
    $older->set('data.name', 'Refused words')->call('save');
    $newer->set('data.name', 'Newest words')->call('save')->assertHasNoErrors();
    $kept = EditorScratchDraft::query()->sole();

    $restored = openRecord($page)
        ->call('restoreEditorScratchDraft', $page->getKey(), $kept->payload, $kept->getKey(), $kept->revision, $kept->content_hash)
        ->assertSet('data.name', 'Refused words');
    stageOneWay($restored, 'saveAsDraftWithLocation');

    expect(storedName(StagedCopies::of($page)))->toBe('Refused words')
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});
