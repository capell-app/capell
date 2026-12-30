<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BulkPublishPagesAction;
use Capell\Admin\Actions\Publishing\RunBulkPublicationTransitionAction;
use Capell\Admin\Tests\Fixtures\Publishing\HeldDraftPart;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/*
 * What somebody builds in the visual editor is kept in the page's draft until the page is published. Publish and Schedule
 * in the list of pages take it along.
 */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    app()->bind('test.draft.name', static fn (): HeldDraftPart => new HeldDraftPart('name'));
    app()->bind('test.draft.meta', static fn (): HeldDraftPart => new HeldDraftPart('meta'));
    app()->tag(['test.draft.name', 'test.draft.meta'], PageDraftPart::TAG);
});

afterEach(function (): void {
    $this->desk->close();
});

it('puts a page nobody sees yet live from the list together with its draft', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    SavePageDraftAction::run($page, $this->desk->editor, $this->desk->twoParts('New page'), null);

    $result = BulkPublishPagesAction::run(new Collection([$page]), $this->desk->editor);

    expect($result->changed())->toBeGreaterThan(0)
        ->and($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($page->name)->toBe('Winter hours')
        ->and(PageDraft::of($page))->toBeNull();
});

it('gives a page nobody sees yet its date from the list with its draft in it', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    SavePageDraftAction::run($page, $this->desk->editor, $this->desk->twoParts('New page'), null);
    $now = CarbonImmutable::now();

    RunBulkPublicationTransitionAction::run(new Collection([$page]), $this->desk->editor, PublicationTransition::SchedulePublish, $now, $now->addWeek());

    expect($page->refresh()->visible_from?->isBefore($now->addMonth()))->toBeTrue()
        ->and($page->name)->toBe('Winter hours')
        ->and(PageDraft::of($page))->toBeNull();
});

it('leaves the page and its draft as they are when the draft cannot go in the page', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    SavePageDraftAction::run($page, $this->desk->editor, $this->desk->twoParts('New page'), null);
    // Somebody renamed the page after the draft was saved. Its own Publish button asks about that first.
    $page->update(['name' => 'Renamed since']);

    $result = BulkPublishPagesAction::run(new Collection([$page]), $this->desk->editor);

    expect($result->changed())->toBe(0)
        ->and($page->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::published)
        ->and($page->name)->toBe('Renamed since')
        ->and(PageDraft::of($page))->not->toBeNull();
});
