<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Events\PageRevisionRecorded;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** Saves as another person, as when a colleague works on the page too. */
function publishButtonColleagueSaves(Closure $save): void
{
    $me = auth()->user();
    assert($me instanceof User);
    test()->actingAs(User::factory()->createOne());
    $save();
    test()->actingAs($me);
}

function publishButtonLivePage(): Page
{
    return Page::factory()->withTranslations()->createOne([
        'name' => 'Live name',
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);
}

function publishButtonDraftPage(): Page
{
    return Page::factory()->withTranslations()->createOne([
        'name' => 'Draft name',
        'visible_from' => now()->addCentury(),
        'visible_until' => null,
    ]);
}

function publishButtonOffSitePage(): Page
{
    return Page::factory()->withTranslations()->createOne([
        'name' => 'Off site name',
        'visible_from' => now()->subMonth(),
        'visible_until' => now()->subDay(),
    ]);
}

function publishButtonVersions(Page $page): int
{
    return DB::table('stored_events')
        ->where('aggregate_uuid', $page->uuid)
        ->where('event_class', PageRevisionRecorded::class)
        ->count();
}

function publishButtonAutosaves(Page $page): int
{
    return collect([EditorScratchDraft::class, PageDraft::class])->sum(static fn (string $kept): int => $kept::query()
        ->where('record_type', $page->getMorphClass())
        ->where('record_id', $page->getKey())
        ->count());
}

/** A page made in the admin has its words in its history. One from a factory gets them there on its first save. */
function publishButtonWithHistory(Page $page): Page
{
    RecordPageVersionAction::run($page->refresh(), PageVersionSource::Edit);

    return $page;
}

/**
 * An editor who may edit pages but not publish them.
 */
function signInPublishButtonContributor(Page $page): User
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = collect(['view_any', 'view', 'update'])->map(fn (string $affix): string => FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: Utils::getConfig()->permissions->separator,
        subject: 'Page',
        case: Utils::getConfig()->permissions->case,
    ))->all();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $editor = test()->createUserWithPermission($permissions);
    $editor->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($editor);

    return $editor;
}

it('offers a publisher Publish on a draft, with Schedule and Save version in its menu and no Unpublish', function (): void {
    $page = publishButtonDraftPage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionVisible('schedulePublish')
        ->assertActionVisible('saveDraft')
        ->assertActionHasLabel('saveDraft', __('capell-admin::button.save_version'))
        ->assertActionHidden('unpublishPage')
        ->assertSee(__('capell-admin::button.publish_options'));
});

it('asks before a draft goes live, saying visitors can see it at once, and publishes only on confirmation', function (): void {
    // Catches: the page editor's Publish taking a draft live in one click with no word on what visitors will see.
    $page = publishButtonDraftPage();

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('save')
        ->assertMountedActionModalSee(__('capell-admin::impact.publish_heading'))
        ->assertMountedActionModalSee(__('capell-admin::impact.publish_description'));

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    $livewire->callMountedAction();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('does not ask again when Publish saves a page that is already live', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('save')
        ->assertActionNotMounted();
});

it('answers each publish with a message of its own, so a closed one never hides the next', function (Closure $page, string $method): void {
    $editor = Livewire::test(EditPage::class, ['record' => $page()->getRouteKey()]);
    $messages = [];

    foreach (['Typed once', 'Typed again'] as $name) {
        $editor->fillForm(['name' => $name])->call($method)->assertHasNoFormErrors();

        resolve(NotificationMailbox::class)->flush();
        $sent = resolve(NotificationMailbox::class)->pull();
        expect($sent)->toHaveCount(1);
        $editor->assertSet('publishedMessageId', $sent[0]['id']);
        $messages[] = $sent[0]['id'];
    }

    expect($messages[1])->not->toBe($messages[0]);
})->with([
    'saving a live page' => [publishButtonLivePage(...), 'save'],
    'publishing a draft' => [fn (): Page => Page::factory()->pending()->withTranslations()->createOne(), 'saveAndPublish'],
]);

it('offers Publish on a live page, with Unpublish in its menu and no Schedule or Save version', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->assertActionHasLabel('save', __('capell-admin::button.publish'))
        ->assertActionVisible('unpublishPage')
        ->assertActionVisible('scheduleUnpublish')
        ->assertActionHidden('schedulePublish')
        ->assertActionHidden('saveDraft');
});

it('shows someone who cannot publish no Publish and no Schedule on a draft', function (): void {
    $page = publishButtonDraftPage();
    signInPublishButtonContributor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionHidden('schedulePublish');
});

it('unpublishes a live page from the Publish menu', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    expect($page->refresh()->isExpired() || $page->isPending())->toBeTrue();
});

it('publishes an unpublished page again from the same editor, after the same confirmation as a draft', function (): void {
    $page = publishButtonLivePage();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired);
    $versions = publishButtonVersions($page);

    $editor->mountAction('save')
        ->assertMountedActionModalSee(__('capell-admin::impact.publish_heading'))
        ->assertMountedActionModalSee(__('capell-admin::impact.publish_description'));

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired);

    $editor->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::message.published_notification'))
        ->assertActionVisible('unpublishPage');

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($page->visible_until)->toBeNull()
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

it('saves a version of an unpublished page without putting it back on the site', function (): void {
    $page = publishButtonOffSitePage();
    $visibleUntil = $page->visible_until?->toDateTimeString();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Kept for later')
        ->callAction('saveDraft')
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Kept for later')
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired)
        ->and($page->visible_until?->toDateTimeString())->toBe($visibleUntil);
});

it('schedules an unpublished page with the words in the form, and keeps it off the site until then', function (): void {
    $page = publishButtonOffSitePage();
    $when = now()->addDays(2)->startOfMinute();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Back in spring')
        ->callAction('schedulePublish', ['publish_at' => $when->toDateTimeString()])
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Back in spring')
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled)
        ->and($page->visible_from?->toDateTimeString())->toBe($when->toDateTimeString())
        ->and($page->visible_until)->toBeNull()
        ->and(Page::query()->publishedDate()->whereKey($page->getKey())->exists())->toBeFalse();
});

it('refuses to put an unpublished page back for someone who cannot publish, who can still save it', function (): void {
    $page = publishButtonOffSitePage();
    signInPublishButtonContributor($page);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionHidden('schedulePublish')
        ->assertActionVisible('saveDraft')
        ->set('data.name', 'Not allowed')
        ->call('saveAndPublish')
        ->assertNotified(__('capell-admin::message.publish_not_allowed'));

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired)
        ->and($page->name)->toBe('Off site name');

    $editor->set('data.name', 'Contributor version')
        ->callAction('saveDraft')
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Contributor version')
        ->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired);
});

it('refuses Publish on an unpublished page once the person loses the permission to publish', function (): void {
    $page = publishButtonOffSitePage();
    $editor = signInPublishButtonContributor($page);
    $editor->givePermissionTo(CapellPermission::PublishPage->name());

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->mountAction('save');

    $editor->revokePermissionTo(CapellPermission::PublishPage->name());
    $component->call('callMountedAction');

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::expired);
});

it('leaves the publish actions out of a page publish panel, which the Publish menu now holds', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertDontSee(__('capell-admin::publish_panel.publishing_actions'));
});

it('autosaves into the page’s one draft, overwritten each time, without saving the page or recording a version', function (): void {
    $page = publishButtonLivePage();
    $versions = publishButtonVersions($page);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    foreach (['First', 'Second', 'Third'] as $name) {
        $editor->set('data.name', $name)->call('autosave');
    }

    $autosave = PageDraft::query()->where('record_id', $page->getKey())->sole();

    expect(publishButtonAutosaves($page))->toBe(1)
        ->and(data_get($autosave->part('form'), 'name'))->toBe('Third')
        ->and($autosave->saved_by)->toEqual(auth()->id())
        ->and($page->refresh()->name)->toBe('Live name')
        ->and(publishButtonVersions($page))->toBe($versions)
        ->and($editor->get('autosavedAt'))->not->toBeNull();
});

it('reopens the editor on the autosaved draft and lists it in History', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Kept through a reload')
        ->call('autosave');

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Kept through a reload');

    $history = $reopened->instance()->getAction(EditPage::VERSION_HISTORY_ACTION)?->getModalContent();

    expect($history)->toBeInstanceOf(View::class)
        ->and($history->getData()['autosavedAt'] ?? null)->toBeInstanceOf(CarbonImmutable::class)
        ->and($page->refresh()->name)->toBe('Live name');
});

it('clears the autosave and records one version when Publish puts the changes live', function (): void {
    $page = publishButtonWithHistory(publishButtonLivePage());
    $versions = publishButtonVersions($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Published name')
        ->call('autosave')
        ->callAction('save')
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Published name')
        ->and(publishButtonAutosaves($page))->toBe(0)
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

it('records one version when Publish saves and publishes a draft', function (): void {
    $page = publishButtonWithHistory(publishButtonDraftPage());
    $versions = publishButtonVersions($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Now live')
        ->callAction('save')
        ->assertHasNoActionErrors();

    expect($page->refresh()->isPending())->toBeFalse()
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

it('tells an editor that someone else has unsaved changes to the page', function (): void {
    $page = publishButtonLivePage();
    $colleague = test()->createUser(['name' => 'Ada Colleague']);

    SaveEditorScratchDraftAction::run(
        record: $page,
        user: $colleague,
        locale: app()->getLocale(),
        context: 'page-editor',
        payload: ['name' => 'Ada was here'],
    );

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey(), 'currentContext' => 'page-editor'])
        ->assertSee('Ada Colleague has unsaved changes from');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Live name');
});

it('says nothing about other people when only you have an autosave', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Mine')
        ->call('autosave');

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey(), 'currentContext' => 'page-editor'])
        ->assertDontSee('has unsaved changes from');
});

it('warns about images without alt text in the publish panel and still publishes the page', function (): void {
    $page = publishButtonDraftPage();
    Media::factory()->model($page)->createOne(['mime_type' => 'image/jpeg']);

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertSee(trans_choice('capell-admin::publish_panel.warning_missing_alt', 1, ['count' => 1]))
        ->assertDontSee(trans_choice('capell-admin::publish_panel.readiness_to_fix', 1, ['count' => 1]));

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('save')
        ->assertHasNoActionErrors();

    expect($page->refresh()->isPending())->toBeFalse();
});

it('gives no alt text warning when no image is attached', function (): void {
    $page = publishButtonDraftPage();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertDontSee(trans_choice('capell-admin::publish_panel.warning_missing_alt', 1, ['count' => 1]));
});

it('gives no alt text warning for an image with alt text or one marked decorative', function (array $meta): void {
    $page = publishButtonDraftPage();
    $media = Media::factory()->model($page)->createOne(['mime_type' => 'image/jpeg']);
    Translation::factory()->translatable($media)->createOne(['meta' => $meta]);

    expect($media->refresh()->isImage())->toBeTrue();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertDontSee(trans_choice('capell-admin::publish_panel.warning_missing_alt', 1, ['count' => 1]));
})->with([
    'alt text' => [['alt' => 'A harbour at dawn']],
    'decorative' => [['decorative' => true]],
]);

it('keeps Save version beside Send for review for someone who cannot publish, saving one version without publishing', function (): void {
    $page = publishButtonWithHistory(publishButtonDraftPage());
    signInPublishButtonContributor($page);
    $versions = publishButtonVersions($page);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionVisible('saveDraft');

    expect($editor->instance()->getAction('saveDraft')?->getColor())->toBe('gray')
        ->and($editor->instance()->getAction('sendForReview')?->getColor())->toBe('primary');

    $editor->set('data.name', 'Author version')
        ->callAction('saveDraft')
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Author version')
        ->and($page->isPending())->toBeTrue()
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

function publishButtonTitlePath(Page $page): string
{
    return sprintf('data.translations.record-%d.title', $page->translations()->firstOrFail()->getKey());
}

it('asks before reopening on an autosave older than the page, and keeps both changed fields until the editor chooses', function (): void {
    $page = publishButtonLivePage();
    $title = publishButtonTitlePath($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'My older name')
        ->set($title, 'My older title')
        ->call('autosave');

    $this->travel(5)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published since']));

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Published since')
        ->assertSet('defaultAction', 'resolveStaleAutosave')
        ->assertActionDisabled('save')
        ->assertActionDisabled('saveDraft')
        ->call('mountDefaultActions');

    // The question opens itself on load, as the page's default action.
    expect(array_column($reopened->instance()->mountedActions, 'name'))->toBe(['resolveStaleAutosave']);

    // Nothing autosaves or saves while the question is open, whatever reaches the server.
    $reopened->set('data.name', 'Typed while asked')
        ->call('autosave')
        ->call('save')
        ->assertNotified(__('capell-admin::scratch_drafts.stale_unanswered'));

    $payload = PageDraft::of($page)?->part('form');

    expect(data_get($payload, 'name'))->toBe('My older name')
        ->and(data_get(['data' => $payload], $title))->toBe('My older title')
        ->and($page->refresh()->name)->toBe('Published since');

    $reopened->call('callMountedAction')
        ->assertSet('data.name', 'My older name')
        ->assertSet($title, 'My older title')
        ->assertSet('autosaveIsStale', false);

    expect($page->refresh()->name)->toBe('Published since');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'My older name')
        ->assertSet($title, 'My older title')
        ->assertSet('defaultAction', null);
});

it('asks before reopening on an autosave when a colleague changed only the page content since', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'My autosave')
        ->call('autosave');

    $this->travel(5)->minutes();
    $updatedAt = $page->refresh()->updated_at;
    // A content-only save changes the translation, not the page row, and records a version.
    publishButtonColleagueSaves(function () use ($page): void {
        $page->translations()->firstOrFail()->update(['title' => 'Colleague title']);
        PageSavedAction::run($page->refresh());
    });

    expect($page->refresh()->updated_at?->toIso8601String())->toBe($updatedAt?->toIso8601String());

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Live name')
        ->assertSet('defaultAction', 'resolveStaleAutosave');
});

it('drops an older autosave when the editor uses the published version', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'My older autosave')
        ->call('autosave');

    $this->travel(5)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published since']));

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(['resolveStaleAutosave', 'useSavedPage'])
        ->assertSet('data.name', 'Published since')
        ->assertSet('autosaveIsStale', false);

    expect(publishButtonAutosaves($page))->toBe(0);
});

it('keeps the older autosave untouched and the question open when Keep mine cannot restore it', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Saved name', 'visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Saved</p>'])->create();
    $path = sprintf('translations.record-%d.content', $translation->getKey());

    // Blocks an HTML editor cannot hold, as after the page's content type changed.
    $payload = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance()->data;
    $payload['name'] = 'Older name';
    data_set($payload, $path, [['type' => 'cards', 'data' => ['title' => 'Older card']]]);
    SaveEditorScratchDraftAction::run(
        record: $page,
        user: auth()->user(),
        locale: app()->getLocale(),
        context: 'page-editor',
        payload: $payload,
    );
    $stored = EditorScratchDraft::query()->where('record_id', $page->getKey())->sole()->payload;

    $this->travel(5)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published since']));

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('resolveStaleAutosave')
        ->assertNotified(__('capell-admin::scratch_drafts.restore_incompatible'))
        ->assertActionMounted('resolveStaleAutosave')
        ->assertSet('autosaveIsStale', true)
        ->assertSet('data.name', 'Published since');

    // The page's draft also names who wrote it.
    expect(PageDraft::of($page)?->part('form'))->toBe([...$stored, KeptPageForm::WRITERS_KEY => [(string) auth()->id()]]);

    // The question is still open, so Use the published version still answers it.
    $reopened->callAction('useSavedPage')
        ->assertSet('autosaveIsStale', false);

    expect(publishButtonAutosaves($page))->toBe(0);
});

it('keeps the question open when the form cannot take what another tab stored since', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Saved name', 'visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Saved</p>'])->create();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My older autosave')->call('autosave');
    $this->travel(5)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published since']));
    $asked = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);

    // Another tab began after that save, and typed blocks that this HTML form cannot hold.
    $draft = PageDraft::query()->sole();
    $payload = [...(array) $draft->part('form'), 'name' => 'Typed since', '_capell_page_version' => $asked->get('pageVersionOpen')];
    data_set($payload, sprintf('translations.record-%d.content', $translation->getKey()), [['type' => 'cards', 'data' => ['title' => 'A card']]]);
    $draft->update(['parts' => ['form' => $payload], 'revision' => (string) Str::uuid()]);

    $asked->callAction('resolveStaleAutosave')
        ->assertNotified(__('capell-admin::scratch_drafts.restore_incompatible'))
        ->assertSet('autosaveIsStale', true)
        ->assertActionMounted('resolveStaleAutosave');
    expect(PageDraft::of($page)?->part('form'))->toBe($payload);
});

it('leaves the older autosave untouched when any other save path runs while the question is open', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'My older name')
        ->call('autosave');

    $this->travel(5)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published since']));

    // A package's draft handler and header button, as Publishing Studio adds them.
    $handler = new class
    {
        /** @var list<string> */
        public array $calls = [];

        public function saveAsDraft(mixed $editor): void
        {
            $this->calls[] = 'saveAsDraft';
        }

        /** @param array<string, mixed> $data */
        public function saveAsDraftWithLocation(mixed $editor, array $data): void
        {
            $this->calls[] = 'saveAsDraftWithLocation';
        }
    };
    app()->instance('capell.workspace.page-draft-handler', $handler);
    app()->instance('tests.autosave-question-extender', new readonly class implements ResourceHeaderActionExtender
    {
        public function supports(string $pageClass): bool
        {
            return is_a($pageClass, EditPage::class, true);
        }

        /** @return list<Action> */
        public function actions(): array
        {
            return [Action::make('saveAsDraftAndPublish')->label('Save as draft and publish')->action(fn (): null => null)];
        }
    });
    app()->tag(['tests.autosave-question-extender'], ResourceHeaderActionExtender::TAG);

    $autosave = fn (): array => PageDraft::query()->where('record_id', $page->getKey())->sole()->only(['parts', 'revision', 'saved_at']);
    $before = $autosave();
    $structure = $page->refresh()->getAttribute('content_structure_override');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', true)
        ->assertActionDisabled('saveAsDraftAndPublish');

    $editor->call('saveAsDraft');

    expect($autosave())->toEqual($before);

    $editor->call('saveAsDraftWithLocation', ['parent_id' => null]);
    expect($autosave())->toEqual($before);

    $editor->instance()->pageTypeContentStructureUpdated(ContentStructure::Blocks);
    expect($autosave())->toEqual($before)
        ->and($page->refresh()->getAttribute('content_structure_override'))->toBe($structure);

    $editor->call('reloadAfterVersionRestore', $page->getKey());
    expect($autosave())->toEqual($before)
        ->and($handler->calls)->toBe([])
        ->and($page->refresh()->name)->toBe('Published since');
});

it('asks before restoring an autosave made against an older copy of the page, even when written after the page changed', function (): void {
    $page = publishButtonLivePage();
    $mine = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    $this->travel(1)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published by a colleague']));
    $this->travel(1)->minutes();

    $mine->set('data.name', 'Typed on the older copy')->call('autosave');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Published by a colleague')
        ->assertSet('defaultAction', 'resolveStaleAutosave');
});

it('reopens on the autosave without asking after its own author unpublishes or sets an unpublish date', function (string $action): void {
    $page = publishButtonLivePage();
    $data = $action === 'scheduleUnpublish' ? ['unpublish_at' => now()->addDays(3)->startOfMinute()->toDateTimeString()] : [];

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Unsaved before the change')
        ->call('autosave')
        ->callAction($action, $data)
        ->assertHasNoActionErrors();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Unsaved before the change')
        ->assertSet('defaultAction', null);
})->with(['unpublishPage', 'scheduleUnpublish']);

it('keeps the autosave when the page is unpublished from the Publish menu', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Unsaved before unpublishing')
        ->call('autosave')
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    expect(data_get(PageDraft::of($page)?->part('form'), 'name'))->toBe('Unsaved before unpublishing');
});

it('records one version when Schedule saves a draft and sets its date', function (): void {
    $page = publishButtonWithHistory(publishButtonDraftPage());
    $versions = publishButtonVersions($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Scheduled name')
        ->callAction('schedulePublish', ['publish_at' => now()->addDays(2)->startOfMinute()->toDateTimeString()])
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Scheduled name')
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

it('hides Unpublish and the unpublish date from someone who cannot publish a live page', function (): void {
    $page = publishButtonLivePage();
    signInPublishButtonContributor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('unpublishPage')
        ->assertActionHidden('scheduleUnpublish');
});
