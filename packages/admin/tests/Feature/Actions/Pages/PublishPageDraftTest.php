<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Tests\Fixtures\Publishing\HeldDraftPart;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * The live page is what visitors see. Publishing must never put half a draft there, or put it over somebody's newer
 * change without a word.
 */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    [$this->page, $this->author, $this->editor, $this->colleague] = [$this->desk->page, $this->desk->author, $this->desk->editor, $this->desk->colleague];
    $this->name = new HeldDraftPart('name');
    $this->meta = new HeldDraftPart('meta');
    app()->bind('test.draft.name', fn (): HeldDraftPart => $this->name);
    app()->bind('test.draft.meta', fn (): HeldDraftPart => $this->meta);
    app()->tag(['test.draft.name', 'test.draft.meta'], PageDraftPart::TAG);
});

afterEach(function (): void {
    $this->desk->close();
});

it('lets nobody publish who may not publish the page, and nobody publish a draft they did not see', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => null], $draft->revision);
    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, $draft->revision))->toThrow(PageDraftSavedMeanwhileException::class)
        ->and(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, null))->toThrow(PageDraftSavedMeanwhileException::class);

    $this->desk->signIn($this->author);
    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->author, PageDraft::of($this->page)?->revision))->toThrow(AuthorizationException::class)
        ->and($this->page->refresh()->name)->toBe('Opening hours');

    // Their own page that nobody sees yet can have a draft, and still needs somebody else to go live.
    $own = $this->desk->pageNamed('Ada’s page', ['visible_from' => now()->addCentury()]);
    $draft = SavePageDraftAction::run($own, $this->author, $this->desk->twoParts('Ada’s page'), null);
    expect(fn (): mixed => PublishPageDraftAction::run($own, $this->author, $draft->revision))->toThrow(AuthorizationException::class)
        ->and($own->refresh()->name)->toBe('Ada’s page');

    PublishPageDraftAction::run($own, $this->author, $draft->revision, makesVisible: false);
    expect($own->refresh()->name)->toBe('Winter hours')->and($own->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);
});

it('publishes every part at once and keeps the page as it was to go back to', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->colleague, $this->desk->twoParts(), null);

    PublishPageDraftAction::run($this->page, $this->editor, $draft->revision);

    $history = resolve(RollbackService::class);
    $version = $history->currentVersion((string) $this->page->uuid);
    expect($this->page->refresh()->only(['name', 'meta']))->toBe(['name' => 'Winter hours', 'meta' => ['note' => 'draft']])
        ->and(PageDraft::query()->count())->toBe(0)
        ->and($version)->toBe(2);

    $history->apply($this->page, $version - 1);
    expect($this->page->refresh()->only(['name', 'meta']))->toBe(['name' => 'Opening hours', 'meta' => ['note' => 'live']]);
});

/**
 * @param  array<array-key, mixed>  $state
 * @return array<array-key, mixed>
 */
function withKeysTurnedRound(array $state): array
{
    return array_map(static fn (mixed $value): mixed => is_array($value) ? withKeysTurnedRound($value) : $value, array_is_list($state) ? $state : array_reverse($state, true));
}

it('adds no version of a page that its history has, when the database holds the keys of that version in another order', function (): void {
    $publish = fn (string $from, string $to): mixed => PublishPageDraftAction::run($this->page, $this->editor, SavePageDraftAction::run($this->page, $this->editor, ['name' => ['from' => $from, 'to' => $to]], null)?->revision);
    $publish('Opening hours', 'Winter hours');

    // As MySQL and PostgreSQL do with a JSON column.
    foreach (DB::table('stored_events')->where('aggregate_uuid', $this->page->uuid)->get() as $event) {
        DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode(withKeysTurnedRound(json_decode((string) $event->event_properties, true)))]);
    }

    $history = resolve(RollbackService::class);
    $version = $history->currentVersion((string) $this->page->uuid);
    $publish('Winter hours', 'Spring hours');

    expect($history->currentVersion((string) $this->page->uuid))->toBe($version + 1);
});

it('adds no version of a page that is as its last version was', function (Closure $meanwhile): void {
    $publish = fn (string $from, string $to): mixed => PublishPageDraftAction::run($this->page, $this->editor, SavePageDraftAction::run($this->page, $this->editor, ['name' => ['from' => $from, 'to' => $to]], null)?->revision);
    PageUrl::factory()->page($this->page)->type(UrlTypeEnum::Redirect)->createOne(['site_id' => $this->page->site_id, 'language_id' => $this->page->site->language_id, 'url' => '/hours']);
    $publish('Opening hours', 'Winter hours');
    $meanwhile($this->page->refresh());

    $history = resolve(RollbackService::class);
    $version = $history->currentVersion((string) $this->page->uuid);
    $publish('Winter hours', 'Spring hours');

    expect($history->currentVersion((string) $this->page->uuid))->toBe($version + 1);
})->with([
    'after a copy of it was saved in a workspace' => [static fn (Page $page): mixed => RecordPageVersionAction::run(
        $page->replicate()->forceFill(['uuid' => $page->uuid, 'workspace_id' => 42, 'name' => 'Holiday hours']),
        PageVersionSource::Edit,
    )],
    'after a visitor followed a redirect to it' => [static fn (Page $page): mixed => $page->pageUrls()->where('type', UrlTypeEnum::Redirect)->sole()->forceFill(['hit_count' => 3, 'last_hit_at' => now()])->saveQuietly()],
]);

it('publishes nothing when one part cannot be written', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    $before = $this->desk->liveRows($this->page);
    $this->meta->before = fn () => throw new RuntimeException('The second part cannot be written.');

    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, $draft->revision))->toThrow(RuntimeException::class, 'second part')
        ->and($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::of($this->page)?->parts)->toBe($this->desk->twoParts());
});

it('publishes nothing over a newer live page until somebody accepts exactly that change', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    $this->page->update(['name' => 'Changed meanwhile']);
    $refusal = function (array $accepted) use ($draft): array {
        try {
            PublishPageDraftAction::run($this->page, $this->editor, $draft->revision, $accepted);
        } catch (PageDraftNotPublishedException $pageDraftNotPublishedException) {
            return $pageDraftNotPublishedException->changedSince;
        }

        return [];
    };

    $first = $refusal([]);
    expect(array_values($first))->toBe(['The name'])->and($this->page->refresh()->name)->toBe('Changed meanwhile');

    $this->page->update(['name' => 'Changed once more']);
    $second = $refusal(array_keys($first));
    expect($second)->toHaveCount(1)->and(array_keys($second))->not->toBe(array_keys($first))->and($this->page->refresh()->name)->toBe('Changed once more');

    expect($refusal(array_keys($second)))->toBe([])->and($this->page->refresh()->name)->toBe('Winter hours');
});

it('publishes nothing when the extension that made a change is gone', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->editor, [...$this->desk->twoParts(), 'polls' => ['open' => true]], null);

    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, $draft->revision))->toThrow(PageDraftNotPublishedException::class, 'extension')
        ->and($this->page->refresh()->name)->toBe('Opening hours')
        ->and(PageDraft::query()->count())->toBe(1);
});

it('makes a page visible with its draft, and leaves both alone when the page is not ready', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    $draft = SavePageDraftAction::run($page, $this->editor, $this->desk->twoParts('New page'), null);
    config(['tests.page_is_ready' => false]);
    Page::updating(static fn (Page $page): ?bool => $page->isDirty('visible_from') && config('tests.page_is_ready') === false ? false : null);

    expect(fn (): mixed => PublishPageDraftAction::run($page, $this->editor, $draft->revision))->toThrow(PageDraftNotPublishedException::class)
        ->and($page->refresh()->name)->toBe('New page')
        ->and(PageDraft::of($page))->not->toBeNull();

    config(['tests.page_is_ready' => true]);
    PublishPageDraftAction::run($page, $this->editor, $draft->revision);

    expect($page->refresh()->name)->toBe('Winter hours')->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});
