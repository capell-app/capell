<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\DiscardPageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/**
 * @param  array<string, mixed>  $payload
 */
function saveEditorScratchDraft(
    Page $page,
    Authenticatable $user,
    string $locale,
    array $payload,
): EditorScratchDraft {
    return SaveEditorScratchDraftAction::run(
        record: $page,
        user: $user,
        locale: $locale,
        context: 'page-editor',
        payload: $payload,
    );
}

it('mounts with the requested locale and restores that locale draft', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();

    saveEditorScratchDraft($page, $editor, 'en', ['name' => 'English draft']);
    saveEditorScratchDraft($page, $editor, 'fr', ['name' => 'French draft']);

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
        'locale' => 'fr',
    ])
        ->assertSet('locale', 'fr')
        ->assertSee('Continue')
        ->call('restore')
        ->assertDispatched(
            'page-scratch-draft-restored',
            pageId: $page->getKey(),
            data: ['name' => 'French draft'],
        );

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
    ])->assertSet('locale', app()->getLocale());
});

it('does not read or mutate a draft for an editor without update authorization', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $unauthorizedEditor = test()->createUser();

    saveEditorScratchDraft($page, $unauthorizedEditor, app()->getLocale(), ['name' => 'Private draft']);

    test()->actingAs($unauthorizedEditor);

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
    ])
        ->assertDontSee('Continue')
        ->call('restore')
        ->assertNotDispatched('page-scratch-draft-restored')
        ->call('discard')
        ->assertNotDispatched('page-scratch-draft-updated');

    expect(EditorScratchDraft::query()
        ->forEditor($unauthorizedEditor, $page, app()->getLocale(), 'page-editor')
        ->exists())->toBeTrue();
});

it('discards the current editor draft and notifies the editor', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();

    saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'Discard me']);

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
    ])
        ->assertSee('Continue')
        ->call('discard')
        ->assertNotified(__('capell-admin::scratch_drafts.discarded'))
        ->assertDontSee('Continue');

    expect(EditorScratchDraft::query()
        ->forEditor($editor, $page, app()->getLocale(), 'page-editor')
        ->exists())->toBeFalse();
});

it('refreshes the panel when its page draft update event is received', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $draft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'Refresh me']);

    $panel = Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
    ])->assertSee('Continue');

    $draft->delete();

    $panel
        ->dispatch('page-scratch-draft-updated', pageId: $page->getKey())
        ->assertDontSee('Continue');
});

it('saves updated edit data and dispatches the panel refresh event', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Saved page']);
    $editor = test()->authenticatedUser();
    $payload = ['name' => 'Recovered page name'];

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])->set('data', $payload)
        ->assertDispatched('page-scratch-draft-updated', pageId: $page->getKey());

    $draft = EditorScratchDraft::query()->sole();

    expect($draft->user_id)->toEqual($editor->getAuthIdentifier())
        ->and(Arr::except($draft->payload, ['_capell_page_version', '_capell_page_draft', '_capell_record_saved_at', '_capell_saved_state', '_capell_made_in', '_capell_admin_locale', '_capell_writers']))->toBe($payload)
        ->and($page->refresh()->name)->toBe('Saved page');
});

it('only applies a restore event for the current page to an authorized editor', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $otherPage = Page::factory()->withTranslations()->createOne();
    $payload = ['name' => 'Restored page name'];

    $component = Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ]);
    $initialData = $component->instance()->data;

    $component
        ->dispatch('page-scratch-draft-restored', pageId: $otherPage->getKey(), data: $payload);

    expect($component->instance()->data)->toBe($initialData);

    $component
        ->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: $payload)
        ->assertSet('data', $payload)
        ->assertNotified(__('capell-admin::scratch_drafts.restored'));
});

it('refreshes the panel when a recovery changes after the panel dispatched a restore', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $draft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'Before']);
    $panel = Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()]);
    $initialData = $component->instance()->data;
    $panel->call('restore', $draft->id, $draft->revision, $draft->content_hash)
        ->assertDispatched('page-scratch-draft-restored');
    $oldRevision = $draft->revision;
    $oldHash = $draft->content_hash;
    $newDraft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'After']);

    $component->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: ['name' => 'Before'], draftId: $draft->id, revision: $oldRevision, contentHash: $oldHash)
        ->assertSet('data', $initialData)
        ->assertNotified(__('capell-admin::scratch_drafts.changed'))
        ->assertDispatched('page-scratch-draft-updated', pageId: $page->getKey());
    $panel->dispatch('page-scratch-draft-updated', pageId: $page->getKey())->assertSee($newDraft->revision);
});

it('preserves the autosave when the matching page publish event is received', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();

    saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'Published page']);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->dispatch('page-publish-state-changed', pageId: $page->getKey())
        ->assertDispatched('page-scratch-draft-updated', pageId: $page->getKey());

    expect(KeptPageForms::sole()['name'])->toBe('Published page');
});

it('opens an interrupted page as it is saved, and keeps changing the words that are restored', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'Saved page']);
    saveEditorScratchDraft($page, test()->authenticatedUser(), app()->getLocale(), ['name' => 'Interrupted changes']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('data.name', 'Saved page');
    KeptPageForms::reopen(EditPage::class, $page)->assertSet('data.name', 'Interrupted changes')->set('data.name', 'New unsaved changes');

    expect(KeptPageForms::sole()['name'])->toBe('New unsaved changes')->and(PageDraft::of($page))->toBeNull();
});

it('rejects stale session writes and deletes even when content changes back', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $context = 'page-editor:' . Str::uuid();
    $save = static fn (string $name, ?string $revision = null): mixed => SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData($page, $editor, app()->getLocale(), ['name' => $name], $context, $revision));
    $first = $save('A');
    $second = $save('B', $first->revision);
    $third = $save('A', $second->revision);
    $stale = $save('stale', $first->revision);
    $discard = DiscardPageEditorScratchDraftAction::run($page, $editor, app()->getLocale(), $context, $first->revision);

    expect($first->wasSaved())->toBeTrue()
        ->and($second->wasSaved())->toBeTrue()
        ->and($third->wasSaved())->toBeTrue()
        ->and($third->revision)->not->toBe($first->revision)
        ->and($stale->wasSaved())->toBeFalse()
        ->and($discard->affectedRows)->toBe(0)
        ->and(EditorScratchDraft::query()->forEditor($editor, $page, app()->getLocale(), $context)->sole()->payload)->toBe(['name' => 'A']);
});

it('refuses to discard a recovery snapshot that changed after it was displayed', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $draft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'A']);
    $previousRevision = $draft->revision;
    saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'B']);
    saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'A']);

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->call('discard', $draft->id, $previousRevision, $draft->content_hash)
        ->assertNotified(__('capell-admin::scratch_drafts.recovery_changed'))
        ->assertSee('Continue');

    expect($draft->fresh())->not->toBeNull()
        ->and($draft->refresh()->revision)->not->toBe($previousRevision);
});

it('refreshes and explains when another editor removed the displayed recovery', function (string $action): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $draft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'Interrupted']);
    $panel = Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->assertSee('Continue');

    $draft->delete();

    $panel->call($action, $draft->id, $draft->revision, $draft->content_hash)
        ->assertNotDispatched('page-scratch-draft-restored')
        ->assertNotified(__('capell-admin::scratch_drafts.recovery_changed'))
        ->assertDontSee('Continue')
        ->assertDontSee(__('capell-admin::page_saving.discard'));
})->with(['restore', 'discard']);

it('goes on keeping words in an editor that was open during an update', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $snapshot = $component->snapshot;
    unset($snapshot['data']['scratchDraftContext'], $snapshot['checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);
    $component->snapshot = $snapshot;
    $component->set('data.name', 'After upgrade')->assertSuccessful();

    expect($component->instance()->scratchDraftContext)->toStartWith('page-editor:')
        ->and(KeptPageForms::sole()['name'])->toBe('After upgrade');
});

it('preserves a newer legacy draft written without a revision token', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = test()->authenticatedUser();
    $draft = saveEditorScratchDraft($page, $editor, app()->getLocale(), ['name' => 'A']);
    $draft->update(['revision' => null]);

    $oldHash = $draft->content_hash;
    $draft->update(['payload' => ['name' => 'B'], 'content_hash' => hash('sha256', json_encode(['name' => 'B'], JSON_THROW_ON_ERROR))]);
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->call('discard', $draft->id, null, $oldHash);
    expect($draft->refresh()->payload)->toBe(['name' => 'B']);
});

it('reconciles a lost response only when the exact editor write already committed', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $user = test()->authenticatedUser();
    $context = 'page-editor:' . Str::uuid();
    $input = new PageEditorScratchDraftInputData($page, $user, app()->getLocale(), ['name' => 'Saved'], $context);
    $first = SavePageEditorScratchDraftAction::run($input);
    $retry = SavePageEditorScratchDraftAction::run($input);
    $different = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData($page, $user, app()->getLocale(), ['name' => 'Other'], $context));
    expect($first->wasSaved())->toBeTrue()->and($retry->wasSaved())->toBeTrue()
        ->and($retry->revision)->toBe($first->revision)->and($different->wasSaved())->toBeFalse();
});

it('goes on keeping the words after somebody threw the kept ones away', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'First');
    EditorScratchDraft::query()->delete();
    $component->set('data.name', 'After it went');

    expect(PageDraft::query()->count())->toBe(0)->and(KeptPageForms::sole()['name'])->toBe('After it went');
});

it('sends the acknowledged form data with the editor saved event', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Acknowledged')
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertDispatched('page-editor-saved', pageId: (int) $page->id)
        ->assertDispatched('page-editor-save-acknowledged', fn (string $event, array $params): bool => $params['pageId'] === $page->id && ($params['data']['name'] ?? null) === 'Acknowledged');
});

it('acknowledges the form when Filament mounts the Save draft action', function (): void {
    app()->instance('capell.workspace.page-draft-handler', new class
    {
        public function saveAsDraft(EditPage $page): void {}
    });

    $page = Page::factory()->withTranslations()->createOne(['visible_from' => PagePublishSentinel::draftValue()]);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Draft acknowledgement')
        ->call('mountAction', 'saveDraft')
        ->assertDispatched('page-editor-save-acknowledged', fn (string $event, array $params): bool => ($params['data']['name'] ?? null) === 'Draft acknowledgement');
});

it('acknowledges the draft only when a mounted confirmation action executes', function (): void {
    $extender = new class implements PageEditExtender
    {
        public function getFormActions(): array
        {
            return [Action::make('saveAsDraft')->requiresConfirmation()->action(function (EditPage $livewire): void {
                $livewire->saveAsDraft();
            })];
        }

        public function getHeaderWidgets(): array
        {
            return [];
        }
    };
    app()->instance('test-confirmed-draft-extender', $extender);
    app()->tag('test-confirmed-draft-extender', PageEditExtender::TAG);

    $page = Page::factory()->withTranslations()->createOne(['visible_from' => PagePublishSentinel::draftValue()]);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Confirmed draft')
        ->call('mountAction', 'saveAsDraft')
        ->assertNotDispatched('page-editor-save-acknowledged')
        ->call('unmountAction')
        ->assertNotDispatched('page-editor-save-acknowledged')
        ->call('mountAction', 'saveAsDraft')
        ->call('callMountedAction')
        ->assertDispatched('page-editor-save-acknowledged', fn (string $event, array $params): bool => ($params['data']['name'] ?? null) === 'Confirmed draft');
});

it('refuses a record class that is not a pageable model', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
        'recordClass' => EditorScratchDraft::class,
    ])->assertNotFound();
});

it('offers a page draft when the editor names the page class', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    saveEditorScratchDraft($page, test()->authenticatedUser(), app()->getLocale(), ['name' => 'Unsaved name']);

    Livewire::test(PageScratchDraftPanel::class, [
        'pageId' => $page->getKey(),
        'recordClass' => Page::class,
    ])->assertSee('Continue');
});
