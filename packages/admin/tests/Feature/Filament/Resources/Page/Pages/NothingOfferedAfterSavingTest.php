<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Support\Publishing\PublishSentinel;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/* What was typed is stored once it is saved, sent, planned or published, so nothing is offered to be restored. */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    Filament::bootCurrentPanel();
    app()->instance(PageApprovals::class, new class implements PageApprovals
    {
        public function areOnFor(Model $record): bool
        {
            return true;
        }

        public function sendForReview(Model $record, Authenticatable $sender): void {}
    });
});

afterEach(fn () => $this->desk->close());

it('offers nothing to restore after the page is stored', function (string $who, string $state, string $action): void {
    $person = $who === 'author' ? $this->desk->author : $this->desk->editor;
    $page = $state === 'live' ? $this->desk->page : $this->desk->pageNamed('Summer fair', ['visible_from' => PublishSentinel::draftValue()]);
    $this->desk->signIn($person);

    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Winter hours')->call('autosave');
    expect(EditorScratchDraft::query()->count())->toBe(1);

    $form->callAction($action, $action === 'schedulePage' ? ['goes_live' => now()->addWeek()->toDateTimeString()] : [])
        ->assertHasNoActionErrors();
    // The browser's timer may still come after it.
    $form->call('autosave');

    expect(EditorScratchDraft::query()->pluck('context')->all())->toBe([]);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('wordsLeftAt', null);
})->with([
    ['author', 'live', 'saveDraft'], ['author', 'live', 'sendForReview'],
    ['author', 'draft', 'saveDraft'], ['author', 'draft', 'sendForReview'],
    ['editor', 'live', 'saveDraft'], ['editor', 'live', 'schedulePage'], ['editor', 'live', 'save'],
    ['editor', 'draft', 'saveDraft'], ['editor', 'draft', 'schedulePage'], ['editor', 'draft', 'save'],
]);
