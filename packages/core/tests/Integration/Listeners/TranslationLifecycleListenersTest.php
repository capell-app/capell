<?php

declare(strict_types=1);

use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Lookup\ArrayCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

it('runs creating, created, and updated listeners for page translations', function (): void {
    Event::fake([PageUrlsRewritten::class]);

    $site = Site::factory()->createOne();
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne([
        'site_id' => $site->id,
        'name' => 'Welcome Home',
    ]);

    $translation = Translation::factory()
        ->translatable($page)
        ->language($language)
        ->state([
            'title' => null,
            'meta' => [],
        ])
        ->create();

    $page->refresh();

    expect($page)
        ->name->toBe('Welcome Home')
        ->translations->toHaveCount(1)
        ->translation->title->toBe('Welcome Home')
        ->pageUrls->toHaveCount(1)
        ->and($page->pageUrl)
        ->url->toBe('/welcome-home')
        ->language_id->toBe($language->id)
        ->site_id->toBe($site->id);

    $translation->meta = [
        'slug' => 'welcome-updated',
    ];
    $translation->save();

    expect($page->pageUrl->fresh())->url->toBe('/welcome-updated');

    Event::assertDispatched(
        PageUrlsRewritten::class,
        fn (PageUrlsRewritten $event): bool => $event->page->is($page)
            && $event->urlChanges === [
                $language->getKey() => [
                    'old' => '/welcome-home',
                    'new' => '/welcome-updated',
                ],
            ]
            && $event->descendantUrlChanges === [],
    );
});

it('rewrites descendant urls when a page translation slug changes', function (): void {
    $site = Site::factory()->createOne();
    $language = Language::factory()->createOne();
    $parent = Page::factory()->createOne(['site_id' => $site->id]);
    $parentTranslation = Translation::factory()
        ->translatable($parent)
        ->language($language)
        ->slug('parent')
        ->create();
    $child = Page::factory()->createOne([
        'site_id' => $site->id,
        'parent_id' => $parent->id,
    ]);
    Translation::factory()
        ->translatable($child)
        ->language($language)
        ->slug('child')
        ->create();

    Event::fake([PageUrlsRewritten::class]);

    $parentTranslation->meta = [
        'slug' => 'renamed-parent',
    ];
    $parentTranslation->save();

    expect($child->pageUrl->fresh())->url->toBe('/renamed-parent/child');
    Event::assertDispatched(
        PageUrlsRewritten::class,
        fn (PageUrlsRewritten $event): bool => $event->page->is($parent)
            && $event->descendantUrlChanges === [
                $child->getKey() => [
                    $language->getKey() => [
                        'old' => '/parent/child',
                        'new' => '/renamed-parent/child',
                    ],
                ],
            ],
    );
});

it('creates page translation metadata without lazy loading its pageable', function (): void {
    $language = Language::factory()->createOne();
    $page = Page::factory()->createOne([
        'name' => 'Strict Loading Page',
    ]);

    $firstTranslation = Translation::factory()
        ->translatable($page)
        ->language($language)
        ->create();

    $secondTranslation = Translation::factory()
        ->translatable(Page::factory()->createOne())
        ->create();

    Model::preventLazyLoading();

    try {
        $translations = Translation::query()
            ->whereKey([$firstTranslation->getKey(), $secondTranslation->getKey()])
            ->get();

        $translation = $translations->firstOrFail(
            fn (Translation $candidate): bool => $candidate->is($firstTranslation),
        );

        $translation->forceFill([
            'title' => null,
            'meta' => [],
        ]);

        Event::dispatch('eloquent.creating: ' . Translation::class, [$translation]);

        expect($translation->relationLoaded('translatable'))->toBeTrue();
        expect($translation->translatable)->toBeInstanceOf(Page::class);
        expect($translation->content)->toBeString();

        expect($translation)
            ->title->toBe('Strict Loading Page')
            ->slug->toBe('strict-loading-page');
    } finally {
        Model::preventLazyLoading(false);
    }
});

it('forgets what was remembered about a page and its languages once a translation is saved or deleted', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $translation = Translation::factory()->translatable($page)->language(Language::factory()->createOne())->create();
    $keys = [
        CacheEnum::siteLanguagesKey($site->id, $translation),
        CacheEnum::relationExistsKey($page, 'translations'),
        CacheEnum::FirstPageByTypeForSite->value . '-contact',
    ];
    $remembered = static fn (string $answer): array => array_map(
        static fn (string $key): mixed => resolve(ArrayCache::class)->remember($key, static fn (): string => $answer),
        $keys,
    );

    expect($remembered('created'))->toBe(['created', 'created', 'created'])
        ->and($remembered('unused'))->toBe(['created', 'created', 'created']);

    $translation->update(['title' => 'Updated title']);
    expect($remembered('saved'))->toBe(['saved', 'saved', 'saved']);

    $translation->delete();
    expect($remembered('deleted'))->toBe(['deleted', 'deleted', 'deleted']);
});

it('rebuilds content graph edges after a page translation is saved', function (): void {
    $embeddedPage = Page::factory()->createOne();
    $blueprint = Blueprint::factory()->contentStructure(ContentStructure::Blocks)->createOne();
    $embeddingPage = Page::factory()->type($blueprint)->createOne();

    Translation::factory()
        ->translatable($embeddingPage)
        ->createOne([
            'content' => [
                [
                    'type' => 'feature',
                    'data' => ['page_id' => $embeddedPage->getKey()],
                ],
            ],
        ]);

    $edgeExists = fn (): bool => ContentGraphEdge::query()
        ->where('source_type', Page::class)
        ->where('source_id', $embeddingPage->getKey())
        ->where('target_type', Page::class)
        ->where('target_id', $embeddedPage->getKey())
        ->where('kind', ContentGraphEdgeKind::FoundOnPage)
        ->exists();

    expect($edgeExists())->toBeFalse();

    $deferredCallbacks = defer();

    expect($deferredCallbacks)->not->toBeEmpty();

    $deferredCallbacks->invoke();

    expect($edgeExists())->toBeTrue();
});

it('rebuilds content graph edges after a real page rollback', function (): void {
    $embeddedPage = Page::factory()->createOne();
    $otherEmbeddedPage = Page::factory()->createOne();
    $blueprint = Blueprint::factory()->contentStructure(ContentStructure::Blocks)->createOne();
    $embeddingPage = Page::factory()->type($blueprint)->createOne();

    $translation = Translation::factory()
        ->translatable($embeddingPage)
        ->createOne([
            'content' => [['type' => 'feature', 'data' => ['page_id' => $embeddedPage->getKey()]]],
        ]);
    $embeddingPage->load('translations');
    $embeddingPage->save();

    $targetVersion = resolve(RollbackService::class)->currentVersion($embeddingPage->uuid);

    $translation->update([
        'content' => [['type' => 'feature', 'data' => ['page_id' => $otherEmbeddedPage->getKey()]]],
    ]);
    defer()->invoke();

    expect(ContentGraphEdge::query()->where('source_id', $embeddingPage->getKey())->where('target_id', $otherEmbeddedPage->getKey())->exists())->toBeTrue();

    ApplyRollbackAction::run($embeddingPage->fresh(), $targetVersion);

    expect(ContentGraphEdge::query()
        ->where('source_id', $embeddingPage->getKey())
        ->where('target_id', $embeddedPage->getKey())
        ->where('kind', ContentGraphEdgeKind::FoundOnPage)
        ->exists())->toBeTrue()
        ->and(ContentGraphEdge::query()
            ->where('source_id', $embeddingPage->getKey())
            ->where('target_id', $otherEmbeddedPage->getKey())
            ->where('kind', ContentGraphEdgeKind::FoundOnPage)
            ->exists())->toBeFalse();
});
