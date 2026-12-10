<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\EventSourcing\Events\PageRevisionRecorded;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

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

function publishButtonVersions(Page $page): int
{
    return DB::table('stored_events')
        ->where('aggregate_uuid', $page->uuid)
        ->where('event_class', PageRevisionRecorded::class)
        ->count();
}

function publishButtonAutosaves(Page $page): int
{
    return EditorScratchDraft::query()
        ->where('record_type', $page->getMorphClass())
        ->where('record_id', $page->getKey())
        ->count();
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

it('leaves the publish actions out of a page publish panel, which the Publish menu now holds', function (): void {
    $page = publishButtonLivePage();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertDontSee(__('capell-admin::publish_panel.publishing_actions'));
});

it('autosaves into one draft per person, overwritten each time, without saving the page or recording a version', function (): void {
    $page = publishButtonLivePage();
    $versions = publishButtonVersions($page);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    foreach (['First', 'Second', 'Third'] as $name) {
        $editor->set('data.name', $name)->call('autosave');
    }

    $autosave = EditorScratchDraft::query()->where('record_id', $page->getKey())->sole();

    expect(publishButtonAutosaves($page))->toBe(1)
        ->and($autosave->payload['name'] ?? null)->toBe('Third')
        ->and($autosave->user_id)->toBe(auth()->id())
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
    $page = publishButtonLivePage();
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
    $page = publishButtonDraftPage();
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

it('gives no alt text warning when every image has alt text or none is attached', function (): void {
    $page = publishButtonDraftPage();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertDontSee(trans_choice('capell-admin::publish_panel.warning_missing_alt', 1, ['count' => 1]));
});
