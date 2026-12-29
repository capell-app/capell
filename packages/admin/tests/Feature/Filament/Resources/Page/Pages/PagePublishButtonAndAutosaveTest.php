<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\KeptPageForms;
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
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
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

it('offers a publisher Publish on a page that is not live, with Save draft and Schedule in its menu and no Unpublish', function (): void {
    Livewire::test(EditPage::class, ['record' => publishButtonDraftPage()->getRouteKey()])
        ->assertActionVisible('save')->assertActionHasLabel('save', 'Publish')
        ->assertActionVisible('schedulePage')
        ->assertActionVisible('saveDraft')->assertActionHasLabel('saveDraft', 'Save draft')
        ->assertActionHidden('unpublishPage');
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

it('offers Save on a live page, with Save as draft, Schedule and Unpublish in its menu', function (): void {
    Livewire::test(EditPage::class, ['record' => publishButtonLivePage()->getRouteKey()])
        ->assertActionVisible('save')->assertActionHasLabel('save', 'Save')
        ->assertActionVisible('saveDraft')->assertActionHasLabel('saveDraft', 'Save as draft')
        ->assertActionVisible('schedulePage')->assertActionVisible('unpublishPage');
});

it('shows someone who cannot publish no Publish and no Schedule on a draft', function (): void {
    $page = publishButtonDraftPage();
    signInPublishButtonContributor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionHidden('schedulePage');
});

it('unpublishes a live page from the Publish menu', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    expect($page->refresh()->isExpired() || $page->isPending())->toBeTrue();
});

it('publishes an unpublished page again from the same editor', function (): void {
    $page = publishButtonLivePage();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('unpublishPage')->assertHasNoActionErrors();
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
    $versions = publishButtonVersions($page);

    $editor->callAction('save')->assertHasNoActionErrors()->assertActionVisible('unpublishPage');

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
        ->callAction('schedulePage', ['goes_live' => $when->toDateTimeString()])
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
        ->assertActionHidden('schedulePage')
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

it('keeps typing for the person who typed it, overwritten each time, without saving the page or recording a version', function (): void {
    $page = publishButtonLivePage();
    $versions = publishButtonVersions($page);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    foreach (['First', 'Second', 'Third'] as $name) {
        $editor->set('data.name', $name)->call('autosave');
    }

    expect(publishButtonAutosaves($page))->toBe(1)
        ->and(KeptPageForms::sole()['name'])->toBe('Third')
        ->and(EditorScratchDraft::query()->sole()->user_id)->toEqual(auth()->id())
        ->and(PageDraft::of($page))->toBeNull()
        ->and($page->refresh()->name)->toBe('Live name')
        ->and(publishButtonVersions($page))->toBe($versions)
        ->and($editor->get('autosavedAt'))->not->toBeNull();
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

it('says nothing about what a colleague typed and did not save', function (): void {
    $page = publishButtonLivePage();

    SaveEditorScratchDraftAction::run(
        record: $page,
        user: test()->createUser(['name' => 'Ada Colleague']),
        locale: app()->getLocale(),
        context: 'page-editor',
        payload: ['name' => 'Ada was here'],
    );

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey(), 'currentContext' => 'page-editor'])
        ->assertDontSee('unsaved changes');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Live name')
        ->assertDontSee('Ada Colleague')
        ->assertDontSee('Ada was here');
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

function publishButtonTitlePath(Page $page): string
{
    return sprintf('data.translations.record-%d.title', $page->translations()->firstOrFail()->getKey());
}

it('warns whoever restores older words when a colleague changed only the page content since', function (): void {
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
        ->assertSet('data.name', 'Live name');
    KeptPageForms::reopen(EditPage::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));
});

it('keeps older words untouched when the form cannot take them back', function (): void {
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

    KeptPageForms::reopen(EditPage::class, $page)
        ->assertNotified(__('capell-admin::scratch_drafts.restore_incompatible'))
        ->assertSet('data.name', 'Published since');

    expect(EditorScratchDraft::query()->sole()->payload)->toBe($stored);
});

it('warns whoever restores words typed on an older copy of the page, even when written after the page changed', function (): void {
    $page = publishButtonLivePage();
    $mine = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    $this->travel(1)->minutes();
    publishButtonColleagueSaves(fn (): bool => $page->update(['name' => 'Published by a colleague']));
    $this->travel(1)->minutes();

    $mine->set('data.name', 'Typed on the older copy')->call('autosave');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Published by a colleague');
    KeptPageForms::reopen(EditPage::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'))->assertSet('data.name', 'Typed on the older copy');
});

it('restores words without a warning after their own author unpublished or set an end date', function (string $action): void {
    $page = publishButtonLivePage();
    $data = $action === 'schedulePage' ? ['comes_down' => now()->addDays(3)->startOfMinute()->toDateTimeString()] : [];

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Unsaved before the change')
        ->call('autosave')
        ->callAction($action, $data)
        ->assertHasNoActionErrors();

    KeptPageForms::reopen(EditPage::class, $page)->assertSet('data.name', 'Unsaved before the change')->assertNotNotified(__('capell-admin::scratch_drafts.restored_older'));
})->with(['unpublishPage', 'schedulePage']);

it('keeps the autosave when the page is unpublished from the Publish menu', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Unsaved before unpublishing')
        ->call('autosave')
        ->callAction('unpublishPage')
        ->assertHasNoActionErrors();

    expect(KeptPageForms::sole()['name'])->toBe('Unsaved before unpublishing');
});

it('records one version when Schedule saves a draft and sets its date', function (): void {
    $page = publishButtonWithHistory(publishButtonDraftPage());
    $versions = publishButtonVersions($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Scheduled name')
        ->callAction('schedulePage', ['goes_live' => now()->addDays(2)->startOfMinute()->toDateTimeString()])
        ->assertHasNoActionErrors();

    expect($page->refresh()->name)->toBe('Scheduled name')
        ->and(publishButtonVersions($page))->toBe($versions + 1);
});

it('hides Unpublish and the unpublish date from someone who cannot publish a live page', function (): void {
    $page = publishButtonLivePage();
    signInPublishButtonContributor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('unpublishPage')
        ->assertActionHidden('schedulePage');
});
