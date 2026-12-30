<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildPageEditorSessionAction;
use Capell\Admin\Actions\Pages\DiscardPageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\RecordPageUrlRedirectsAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorLockAction;
use Capell\Admin\Actions\Pages\SavePageAuthoringAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Data\Pages\PageAuthoringInputData;
use Capell\Admin\Data\Pages\PageEditorLockRequestData;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Data\Pages\PageUrlRedirectRequestData;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\PageEditorLockStatus;
use Capell\Admin\Enums\PageEditorScratchDraftStatus;
use Capell\Admin\Tests\Fixtures\RetainedDraftSubclassPage;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Redirects\RedirectUrlRecorder;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

afterEach(function (): void {
    Date::setTestNow();
});

it('records only confirmed page url changes with one language lookup', function (): void {
    $page = Page::factory()->createOne();
    $language = Language::factory()->createOne();
    $otherLanguage = Language::factory()->createOne();
    $languageQueries = 0;

    $recorder = new class implements RedirectUrlRecorder
    {
        /** @var list<array{page_id: int, language_id: int, url: string}> */
        private array $recorded = [];

        public function record(Pageable $pageable, Language $language, string $url): void
        {
            assert($pageable instanceof Page);

            $this->recorded[] = [
                'page_id' => (int) $pageable->getKey(),
                'language_id' => (int) $language->getKey(),
                'url' => $url,
            ];
        }

        /** @return list<array{page_id: int, language_id: int, url: string}> */
        public function recorded(): array
        {
            return $this->recorded;
        }
    };

    app()->instance(RedirectUrlRecorder::class, $recorder);

    DB::listen(function (QueryExecuted $query) use (&$languageQueries): void {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'languages')) {
            $languageQueries++;
        }
    });

    $result = RecordPageUrlRedirectsAction::run(new PageUrlRedirectRequestData(
        page: $page,
        submittedUrls: [
            $language->getKey() => '/old-page',
            $otherLanguage->getKey() => '/tampered',
        ],
        expectedUrls: [
            $language->getKey() => '/old-page',
            $otherLanguage->getKey() => '/different-page',
        ],
    ));

    expect($result)
        ->acceptedCount->toBe(1)
        ->recordedCount->toBe(1)
        ->and($recorder->recorded())->toBe([[
            'page_id' => (int) $page->getKey(),
            'language_id' => (int) $language->getKey(),
            'url' => '/old-page',
        ]])
        ->and($languageQueries)->toBe(1);
});

it('keeps page saved processing ahead of redirect recording', function (): void {
    $page = Page::factory()->createOne();
    $language = Language::factory()->createOne();
    $recorder = new class implements RedirectUrlRecorder
    {
        /** @var list<string> */
        private array $order = [];

        public function markPageSaved(): void
        {
            $this->order[] = 'page-saved';
        }

        public function record(Pageable $pageable, Language $language, string $url): void
        {
            $this->order[] = 'redirect-recorded';
        }

        /** @return list<string> */
        public function order(): array
        {
            return $this->order;
        }
    };

    Event::listen(PageSaved::class, function () use ($recorder): void {
        $recorder->markPageSaved();
    });

    app()->instance(RedirectUrlRecorder::class, $recorder);

    $result = SavePageAuthoringAction::run(new PageAuthoringInputData(
        page: $page,
        formData: ['name' => 'Ordered page save'],
        previousUrls: [$language->getKey() => '/old-page'],
        recordRedirects: true,
    ));

    expect($result->redirectsRecorded)->toBe(1)
        ->and($recorder->order())->toBe(['page-saved', 'redirect-recorded']);
});

it('takes the addresses a page had from its caller and never from the form', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne();
    PageUrl::factory()
        ->page($page)
        ->site($page->site)
        ->language($language)
        ->state(['url' => '/new'])
        ->create();

    // The edit form's state is the browser's, so a key added there by hand arrives here.
    SavePageAuthoringAction::run(new PageAuthoringInputData(
        page: $page,
        formData: ['_previous_urls' => [$language->getKey() => '/sent-by-hand']],
    ));

    expect(PageUrl::query()->where('url', '/sent-by-hand')->exists())->toBeFalse();
});

it('returns typed lock decisions without adding writes to the conflict path', function (): void {
    Date::setTestNow('2026-08-21 10:00:00');

    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $owner = test()->createUser(['name' => 'Lock owner']);

    ContentLock::query()->create([
        'user_id' => $owner->getAuthIdentifier(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    $lockWrites = 0;

    DB::listen(function (QueryExecuted $query) use (&$lockWrites): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'content_locks') && preg_match('/^(insert|update|delete)/', $sql) === 1) {
            $lockWrites++;
        }
    });

    $result = ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
        record: $page,
        user: $editor,
        operation: PageEditorLockOperation::Save,
    ));

    expect($result->status)->toBe(PageEditorLockStatus::Conflict)
        ->and($result->isBlocked())->toBeTrue()
        ->and($result->owner())->toBeInstanceOf(Authenticatable::class)
        ->and($result->owner()?->getAuthIdentifier())->toBe($owner->getAuthIdentifier())
        ->and($lockWrites)->toBe(0);
});

it('owns the lock for open save and takeover operations', function (string $operationValue): void {
    Date::setTestNow('2026-08-21 10:00:00');

    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $operation = PageEditorLockOperation::from($operationValue);

    if ($operation === PageEditorLockOperation::TakeOver) {
        $owner = test()->createUser();

        ContentLock::query()->create([
            'user_id' => $owner->getAuthIdentifier(),
            'model_type' => $page->getMorphClass(),
            'model_id' => $page->getKey(),
            'expires_at' => Date::now()->addMinutes(15),
        ]);
    }

    $result = ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
        record: $page,
        user: $editor,
        operation: $operation,
    ));

    expect($result->status)->toBe(PageEditorLockStatus::Owned)
        ->and($result->isBlocked())->toBeFalse()
        ->and($result->lock?->user_id)->toBe($editor->getAuthIdentifier());
})->with([
    'open' => 'open',
    'save' => 'save',
    'takeover' => 'takeover',
]);

it('builds raw editor session configuration without translated presentation', function (): void {
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();

    $session = BuildPageEditorSessionAction::run(
        page: $page,
        user: $editor,
        locale: 'fr',
        heartbeatUrl: '/admin/pages/1/content-lock/heartbeat',
        releaseUrl: '/admin/pages/1/content-lock/release',
        logoutUrl: '/admin/logout',
        csrfToken: 'csrf-token',
        initialConflict: true,
    );

    expect($session->configuration())->toBe([
        'heartbeatUrl' => '/admin/pages/1/content-lock/heartbeat',
        'releaseUrl' => '/admin/pages/1/content-lock/release',
        'logoutUrl' => '/admin/logout',
        'csrfToken' => 'csrf-token',
        'intervalMs' => 30000,
        'initialConflict' => true,
        'pageId' => (int) $page->getKey(),
        'storageKey' => sprintf('capell:page-editor:%s:%s:fr', $editor->getAuthIdentifier(), $page->getKey()),
        'formSelector' => '#form',
        'localDraftDebounceMs' => 750,
        'localDraftTtlMs' => 86_400_000,
        'localDraftVersion' => 1,
    ]);
});

it('keeps browser recovery drafts separate for content types with the same record id', function (): void {
    $page = Page::factory()->createOne();
    $map = Relation::morphMap();
    Relation::morphMap(['companion_page' => RetainedDraftSubclassPage::class]);
    try {
        $companion = new RetainedDraftSubclassPage;
        $companion->setRawAttributes($page->getAttributes());
        $editor = test()->actingAsAdmin()->authenticatedUser();
        $sessions = [];
        foreach ([$page, $companion] as $record) {
            $sessions[] = BuildPageEditorSessionAction::run(
                page: $record,
                user: $editor,
                locale: 'en',
                heartbeatUrl: '',
                releaseUrl: '',
                logoutUrl: '/admin/logout',
                csrfToken: null,
                initialConflict: false,
            );
        }

        expect($sessions[0]->storageKey)->not->toBe($sessions[1]->storageKey)
            ->and($sessions[0]->pageId)->toBe($sessions[1]->pageId);
    } finally {
        Relation::morphMap($map, merge: false);
    }
});

it('saves and discards editor scratch drafts through typed outcomes', function (): void {
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();

    $saved = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: ['name' => 'Recovered page name'],
    ));

    expect($saved->status)->toBe(PageEditorScratchDraftStatus::Saved)
        ->and($saved->affectedRows)->toBe(1)
        ->and(EditorScratchDraft::query()->sole()->payload)->toBe(['name' => 'Recovered page name']);

    $discarded = DiscardPageEditorScratchDraftAction::run(
        page: $page,
        user: $editor,
        locale: 'en',
    );

    expect($discarded->status)->toBe(PageEditorScratchDraftStatus::Discarded)
        ->and($discarded->affectedRows)->toBe(1)
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('discards editor scratch drafts for a page that an extension global scope hides from ordinary queries', function (): void {
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();

    SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: ['name' => 'Recovered page name'],
    ));

    $hiddenId = $page->getKey();

    Page::addGlobalScope('hide-test-page', fn (Builder $query): Builder => $query->whereKeyNot($hiddenId));

    try {
        $discarded = DiscardPageEditorScratchDraftAction::run(
            page: $page,
            user: $editor,
            locale: 'en',
        );
    } finally {
        Page::clearBootedModels();
    }

    expect($discarded->status)->toBe(PageEditorScratchDraftStatus::Discarded)
        ->and($discarded->affectedRows)->toBe(1)
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('does not write a scratch draft while another editor owns the page lock', function (): void {
    Date::setTestNow('2026-08-21 10:00:00');

    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $owner = test()->createUser();

    ContentLock::query()->create([
        'user_id' => $owner->getAuthIdentifier(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => Date::now()->addMinutes(15),
    ]);

    $result = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: ['name' => 'Blocked draft'],
    ));

    expect($result->status)->toBe(PageEditorScratchDraftStatus::Locked)
        ->and($result->affectedRows)->toBe(0)
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('extends a scratch draft expiry when unchanged content is synced', function (): void {
    Date::setTestNow('2026-08-21 10:00:00');
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $sync = fn (?string $revision): mixed => SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: ['name' => 'Draft'],
        context: 'page-editor:expiry-test',
        expectedRevision: $revision,
    ));
    $first = $sync(null);
    $expiry = EditorScratchDraft::query()->sole()->expires_at;
    Date::setTestNow('2026-08-21 10:10:00');

    $repeat = $sync($first->revision);

    expect($repeat->status)->toBe(PageEditorScratchDraftStatus::Saved)
        ->and(EditorScratchDraft::query()->sole()->expires_at->greaterThan($expiry))->toBeTrue();
});

it('rejects an unchanged sync when another editor has acquired the page lock', function (): void {
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $sync = fn (?string $revision): mixed => SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: ['name' => 'Draft'],
        context: 'page-editor:lock-test',
        expectedRevision: $revision,
    ));
    $first = $sync(null);
    $owner = test()->createUser();
    ContentLock::query()->create([
        'user_id' => $owner->getAuthIdentifier(), 'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(), 'expires_at' => Date::now()->addMinutes(15),
    ]);

    expect($sync($first->revision)->status)->toBe(PageEditorScratchDraftStatus::Locked);
});

it('keeps the revision when an editor sync repeats the saved content', function (): void {
    $page = Page::factory()->createOne();
    $editor = test()->actingAsAdmin()->authenticatedUser();
    $sync = fn (array $payload, ?string $expectedRevision): mixed => SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: $editor,
        locale: 'en',
        payload: $payload,
        context: 'page-editor:sync-test',
        expectedRevision: $expectedRevision,
    ));

    $first = $sync(['name' => 'Draft name'], null);

    $repeat = $sync(['name' => 'Draft name'], $first->revision);

    $changed = $sync(['name' => 'Changed name'], $first->revision);

    expect($first->status)->toBe(PageEditorScratchDraftStatus::Saved)
        ->and($repeat->status)->toBe(PageEditorScratchDraftStatus::Saved)
        ->and($repeat->affectedRows)->toBe(0)
        ->and($repeat->revision)->toBe($first->revision)
        ->and($changed->status)->toBe(PageEditorScratchDraftStatus::Saved)
        ->and($changed->affectedRows)->toBe(1)
        ->and($changed->revision)->not->toBe($first->revision)
        ->and(EditorScratchDraft::query()->sole()->payload)->toBe(['name' => 'Changed name']);
});
