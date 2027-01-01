<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Data\Pages\PageSavingData;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Events\PageDraftScheduleStopped;
use Capell\Core\Models\PageDraft;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    Date::setTestNow('2026-12-26 14:10:00');
    $this->desk = new PageDraftDesk;
    $this->ways = static fn (PageSavingData $saving): array => [$saving->standing, $saving->main, $saving->menu, $saving->hasPreview];
});

afterEach(function (): void {
    $this->desk->close();
});

it('gives a live page Save, and a page that is not live Publish with Save draft behind its arrow', function (): void {
    $live = ResolvePageSavingAction::run($this->desk->page, $this->desk->editor);
    $new = ResolvePageSavingAction::run($this->desk->pageNamed('New', ['visible_from' => PagePublishSentinel::draftValue()]), $this->desk->editor);
    $down = ResolvePageSavingAction::run($this->desk->pageNamed('Old', ['visible_until' => now()->subHour()]), $this->desk->editor);

    expect(($this->ways)($live))->toBe([PageStandingEnum::Live, SaveButtonEnum::Save, [SaveMenuEnum::SaveAsDraft, SaveMenuEnum::Schedule, SaveMenuEnum::Unpublish], false])
        ->and($live->line)->toBeNull()
        ->and($live->shortcut())->toBe(SaveButtonEnum::Save)
        ->and(($this->ways)($new))->toBe([PageStandingEnum::Draft, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Schedule], true])
        ->and($new->shortcut())->toBe(SaveButtonEnum::SaveDraft)
        ->and(($this->ways)($down))->toBe([PageStandingEnum::NotLive, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Schedule], true]);
});

it('says whose draft waits on a live page, and publishes that', function (): void {
    SavePageDraftAction::run($this->desk->page, $this->desk->author, $this->desk->twoParts(), null);

    $saving = ResolvePageSavingAction::run($this->desk->page, $this->desk->editor);

    expect(($this->ways)($saving))->toBe([PageStandingEnum::Live, SaveButtonEnum::Publish, [SaveMenuEnum::SaveDraft, SaveMenuEnum::Schedule, SaveMenuEnum::Unpublish], true])
        ->and($saving->line?->text)->toBe('You have changes that are not live')
        ->and($saving->line?->draftBy)->toBe('Draft by Ada Author, today 14:10')
        ->and($saving->line?->liveUrl)->toBeString()
        ->and($saving->line?->canDiscard)->toBeTrue();
});

it('says when a page goes live and comes down, and leaves the dates to who may publish', function (): void {
    $page = $this->desk->pageNamed('Sale', ['visible_from' => '2027-01-03 09:00:00', 'visible_until' => '2027-01-31 18:00:00']);

    $saving = ResolvePageSavingAction::run($page, $this->desk->editor);

    expect(($this->ways)($saving))->toBe([PageStandingEnum::Scheduled, SaveButtonEnum::SaveDraft, [SaveButtonEnum::Publish], true])
        ->and($saving->mainLabel())->toBe('Save')
        ->and($saving->shortcut())->toBe(SaveButtonEnum::SaveDraft)
        ->and($saving->line?->text)->toBe('Goes live 3 January 2027, 09:00. Comes down 31 January 2027, 18:00')
        ->and($saving->line?->canChangeSchedule)->toBeTrue()
        ->and(ResolvePageSavingAction::run($page, $this->desk->author)->line?->canChangeSchedule)->toBeFalse();
});

it('gives somebody who may not publish only Save draft, or Send for review where the site works with approvals', function (): void {
    foreach ([$this->desk->page, $this->desk->pageNamed('New', ['visible_from' => PagePublishSentinel::draftValue()])] as $page) {
        $saving = ResolvePageSavingAction::run($page, $this->desk->author);

        expect([$saving->main, $saving->menu, $saving->shortcut()])->toBe([SaveButtonEnum::SaveDraft, [], SaveButtonEnum::SaveDraft]);
    }

    app()->instance(PageApprovals::class, new class implements PageApprovals
    {
        public function areOnFor(Model $record): bool
        {
            return true;
        }

        public function sendForReview(Model $record, Authenticatable $sender): void {}
    });

    $author = ResolvePageSavingAction::run($this->desk->page, $this->desk->author);
    $editor = ResolvePageSavingAction::run($this->desk->page, $this->desk->editor);

    expect([$author->main, $author->menu, $author->shortcut()])->toBe([SaveButtonEnum::SendForReview, [SaveMenuEnum::SaveDraft], SaveButtonEnum::SaveDraft])
        ->and($editor->main)->toBe(SaveButtonEnum::Save);
});

it('offers nothing to somebody who may not edit the page', function (): void {
    $page = $this->desk->page;

    expect(ResolvePageSavingAction::run($page, null)->main)->toBeNull();

    $page->delete();

    expect(ResolvePageSavingAction::run($page, $this->desk->editor)->main)->toBeNull();
});

it('stops a draft from going live by itself when somebody who may not publish changes it', function (): void {
    Event::fake([PageDraftScheduleStopped::class]);
    $draft = SavePageDraftAction::run($this->desk->page, $this->desk->editor, $this->desk->twoParts(), null);
    $draft->fill(['goes_live_at' => now()->addDay(), 'scheduled_by' => $this->desk->editor->id])->save();

    $draft = SavePageDraftAction::run($this->desk->page, $this->desk->colleague, ['name' => ['from' => 'Opening hours', 'to' => 'Cleo’s']], $draft->revision);
    expect($draft->goes_live_at)->not->toBeNull();

    SavePageDraftAction::run($this->desk->page, $this->desk->author, ['name' => ['from' => 'Opening hours', 'to' => 'Ada’s']], $draft->revision);

    expect(PageDraft::of($this->desk->page)?->goes_live_at)->toBeNull()
        ->and(PageDraft::of($this->desk->page)?->scheduled_by)->toBeNull();
    Event::assertDispatched(fn (PageDraftScheduleStopped $event): bool => $event->scheduledBy?->is($this->desk->editor) && $event->changedBy->is($this->desk->author));
});
