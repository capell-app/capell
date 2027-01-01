<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

/*
 * An Author sends a page for review and leaves it open. An Editor publishes it meanwhile.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-26 14:10:00');
    $this->desk = new PageDraftDesk;
    app()->instance(PageApprovals::class, new class implements PageApprovals
    {
        public function areOnFor(Model $record): bool
        {
            return true;
        }

        public function sendForReview(Model $record, Authenticatable $sender): void {}
    });
    $this->page = $this->desk->pageNamed('Craft evenings', ['visible_from' => PagePublishSentinel::draftValue()]);
    Filament::bootCurrentPanel();
});

afterEach(function (): void {
    $this->desk->close();
});

it('lets an Editor publish a page that its Author sent for review and still has open', function (): void {
    $this->desk->signIn($this->desk->author);
    $author = Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->set('data.name', 'Winter craft evenings')
        ->callAction('sendForReview')
        ->assertDispatched('content-lock-let-go', pageId: $this->page->id);

    $this->desk->signIn($this->desk->editor);
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])
        ->assertSet('data.name', 'Winter craft evenings')
        ->callAction('save')
        ->assertNotNotified(__('capell-admin::message.content_lock_not_saved', ['name' => 'Ada Author']));

    expect($this->page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($this->page->name)->toBe('Winter craft evenings');

    // The Author types on in the tab that was open all the time. The Editor has closed theirs.
    ContentLock::query()->delete();
    $this->desk->signIn($this->desk->author);
    $author->set('data.name', 'Craft evenings for all')->call('lookForNewerSave')->assertSet('newerSaveBy', 'Ed Editor');
    $author->callAction('saveDraft');

    // What the Editor published stands, and the Author's words are kept for them.
    expect($this->page->refresh()->name)->toBe('Winter craft evenings')
        ->and(EditorScratchDraft::query()->where('user_id', $this->desk->author->id)->sole()->payload['name'])->toBe('Craft evenings for all');
});

it('keeps the page for whoever only saves a draft', function (): void {
    $this->desk->signIn($this->desk->author);
    Livewire::test(EditPage::class, ['record' => $this->page->getRouteKey()])->set('data.name', 'Winter craft evenings')->callAction('saveDraft');

    expect(ContentLock::query()->forModel($this->page)->sole()->isOwnedBy($this->desk->author))->toBeTrue();
});
