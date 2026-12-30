<?php

declare(strict_types=1);

use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\PreviewSiteDeletionImpactAction;
use Capell\Core\Actions\RestoreSiteAction;
use Capell\Core\Contracts\Privacy\RetainsSiteRecords;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageSaved;
use Capell\Core\Exceptions\SiteHasRetainedRecordsException;
use Capell\Core\Models\DeletionBatch;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\MediaRestoredWithOwner;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertSoftDeleted;

it('previews and soft deletes site-owned records', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $childPage = Page::factory()->site($site)->layout($layout)->parent($page)->withTranslations()->create();

    $pageUrl = PageUrl::factory()
        ->site($site)
        ->page($page)
        ->state(['language_id' => $site->language_id])
        ->create();

    $childPageUrl = PageUrl::factory()
        ->site($site)
        ->page($childPage)
        ->state(['language_id' => $site->language_id])
        ->create();

    $siteTranslation = $site->translations()->firstOrFail();
    $pageTranslation = $page->translations()->firstOrFail();
    $childPageTranslation = $childPage->translations()->firstOrFail();
    $siteDomain = $site->siteDomains()->firstOrFail();

    $impact = PreviewSiteDeletionImpactAction::run($site);

    expect($impact)
        ->pages->toBe(2)
        ->siteDomains->toBe(1)
        ->layouts->toBe(1)
        ->pageUrls->toBe(4)
        ->translations->toBe(3);

    DeleteSiteAction::run($site);

    assertSoftDeleted($site);
    assertSoftDeleted($layout);
    assertSoftDeleted($page);
    assertSoftDeleted($childPage);
    assertSoftDeleted($pageUrl);
    assertSoftDeleted($childPageUrl);
    assertSoftDeleted($siteDomain);
    assertModelExists($siteTranslation);
    assertModelExists($pageTranslation);
    assertModelExists($childPageTranslation);
});

it('restores only records deleted by the site deletion batch', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $activeLayout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $previouslyDeletedLayout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $activePage = Page::factory()->site($site)->layout($activeLayout)->withTranslations()->create();
    $previouslyDeletedPage = Page::factory()->site($site)->layout($previouslyDeletedLayout)->withTranslations()->create();

    $activePageUrl = PageUrl::factory()
        ->site($site)
        ->page($activePage)
        ->state(['language_id' => $site->language_id])
        ->create();

    $previouslyDeletedPageUrl = PageUrl::factory()
        ->site($site)
        ->page($previouslyDeletedPage)
        ->state(['language_id' => $site->language_id])
        ->create();

    $previouslyDeletedDomain = SiteDomain::factory()
        ->site($site)
        ->state(['language_id' => $site->language_id])
        ->create();

    $activeTranslation = $activePage->translations()->firstOrFail();
    $previouslyDeletedTranslation = $previouslyDeletedPage->translations()->firstOrFail();

    $previouslyDeletedPageUrl->delete();
    $previouslyDeletedPage->delete();
    $previouslyDeletedDomain->delete();
    $previouslyDeletedLayout->delete();

    DeleteSiteAction::run($site);

    Event::fake([
        FrontendSurrogateKeysInvalidated::class,
        PageSaved::class,
    ]);

    RestoreSiteAction::run(Site::withTrashed()->findOrFail($site->getKey()));

    assertModelExists($site->refresh());
    assertModelExists($activeLayout->refresh());
    assertModelExists($activePage->refresh());
    assertModelExists($activePageUrl->refresh());
    assertModelExists($activeTranslation->refresh());
    assertModelExists($previouslyDeletedTranslation->refresh());

    assertSoftDeleted($previouslyDeletedLayout);
    assertSoftDeleted($previouslyDeletedPage);
    assertSoftDeleted($previouslyDeletedPageUrl);
    assertSoftDeleted($previouslyDeletedDomain);

    Event::assertDispatched(
        FrontendSurrogateKeysInvalidated::class,
        fn (FrontendSurrogateKeysInvalidated $event): bool => $event->surrogateKeys === ['site-' . $site->getKey()],
    );

    Event::assertDispatched(
        PageSaved::class,
        fn (PageSaved $event): bool => $event->page instanceof Page && $event->page->is($activePage),
    );
});

it('deletes and brings back a site that holds one address several times for the same page', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $own = $page->pageUrls()->whereNull('type')->firstOrFail();
    $alias = ['site_id' => $site->getKey(), 'language_id' => $own->language_id, 'pageable_type' => $own->pageable_type, 'pageable_id' => $own->pageable_id, 'url' => '/sitemap-xml', 'type' => 'alias', 'status' => true];
    // Written past the model, as earlier versions did: the table itself takes them.
    PageUrl::query()->insert([$alias, $alias, $alias, [...$alias, 'url' => $own->url, 'type' => 'redirect']]);
    $first = PageUrl::query()->where('url', '/sitemap-xml')->orderBy('id')->firstOrFail();

    $this->freezeSecond();

    expect(DeleteSiteAction::run($site))->toBeTrue()
        ->and(PageUrl::query()->whereBelongsTo($site)->count())->toBe(0)
        ->and(RestoreSiteAction::run(Site::withTrashed()->findOrFail($site->getKey())))->toBeTrue()
        ->and(PageUrl::query()->where('url', '/sitemap-xml')->pluck('id')->all())->toBe([$first->getKey()])
        ->and(PageUrl::query()->where('url', $own->url)->whereBelongsTo($site)->pluck('id')->all())->toBe([$own->getKey()]);
});

it('brings back the logo and layout photos that went to the trash while the site was in the bin', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $removedBefore = Media::factory()->model($layout)->create(['deleted_at' => now()->subDay()]);
    $photos = collect([$site, $layout, $page])->map(fn (Site|Layout|Page $owner): Media => Media::factory()->model($owner)->create());
    $libraryFile = Media::factory()->model($site)->create(['collection_name' => 'uploads']);
    DeleteSiteAction::run($site);
    $photos->concat([$libraryFile])->each(fn (Media $media): ?bool => $media->delete());

    expect(RestoreSiteAction::run(Site::withTrashed()->findOrFail($site->getKey())))->toBeTrue();

    expect(Media::query()->pluck('id')->all())->toEqualCanonicalizing($photos->pluck('id')->all())
        ->and($removedBefore->refresh()->trashed())->toBeTrue()
        ->and($libraryFile->refresh()->trashed())->toBeTrue()
        ->and(resolve(MediaRestoredWithOwner::class)->take())->toBe(3);
});

it('counts no photos for a restore that is undone', function (): void {
    $layout = Layout::factory()->createOne();
    $photo = Media::factory()->model($layout)->create();
    $layout->delete();
    $photo->delete();

    try {
        DB::transaction(static function () use ($layout): void {
            DB::transaction(static fn () => $layout->restore());

            throw new RuntimeException('Undone');
        });
    } catch (RuntimeException) {
    }

    expect($photo->refresh()->trashed())->toBeTrue()
        ->and(resolve(MediaRestoredWithOwner::class)->take())->toBe(0);
});

it('cleans site-owned records on force delete', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $pageUrl = PageUrl::factory()
        ->site($site)
        ->page($page)
        ->state(['language_id' => $site->language_id])
        ->create();
    $siteDomain = $site->siteDomains()->firstOrFail();
    $siteTranslation = $site->translations()->firstOrFail();
    $pageTranslation = $page->translations()->firstOrFail();

    $site->forceDelete();

    assertDatabaseMissing((new Site)->getTable(), ['id' => $site->getKey()]);
    assertDatabaseMissing((new Layout)->getTable(), ['id' => $layout->getKey()]);
    assertDatabaseMissing((new Page)->getTable(), ['id' => $page->getKey()]);
    assertDatabaseMissing((new PageUrl)->getTable(), ['id' => $pageUrl->getKey()]);
    assertDatabaseMissing((new SiteDomain)->getTable(), ['id' => $siteDomain->getKey()]);
    assertDatabaseMissing((new Translation)->getTable(), ['id' => $siteTranslation->getKey()]);
    assertDatabaseMissing((new Translation)->getTable(), ['id' => $pageTranslation->getKey()]);
});

it('refuses the whole site restore batch when any deleted domain claims an inaccessible origin', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->id]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $domain = SiteDomain::factory()->site($site)->create(['scheme' => null, 'domain' => 'owned.test', 'path' => '/claimed']);
    $safeDomain = SiteDomain::factory()->site($site)->create(['domain' => 'safe.test']);
    DeleteSiteAction::run($site);
    $foreign = Site::factory()->createOne();
    SiteDomain::factory()->site($foreign)->create(['scheme' => 'http', 'domain' => 'owned.test', 'path' => '/']);
    config(['capell-frontend.default_scheme' => 'https']);
    $actor = User::factory()->createOne();
    $actor->assignedSiteIds = collect([$site->id]);

    test()->actingAs($actor);

    expect(fn () => RestoreSiteAction::run($site->refresh()))->toThrow(ValidationException::class);
    foreach ([$site, $layout, $page, $domain, $safeDomain] as $record) {
        expect($record->refresh()->trashed())->toBeTrue();
    }

    expect(DeletionBatch::query()->where('root_id', $site->id)->firstOrFail()->restored_at)->toBeNull();
    expect(PageUrl::withTrashed()->where('site_id', $site->id)->whereNull('deleted_at')->exists())->toBeFalse();
});

it('checks active domain claims when restoring a legacy site without a deletion batch', function (): void {
    $site = Site::factory()->createOne();
    $domain = SiteDomain::factory()->site($site)->create(['scheme' => null, 'domain' => 'legacy.test', 'path' => '/claimed']);
    $site->delete();
    $foreign = Site::factory()->createOne();
    SiteDomain::factory()->site($foreign)->create(['scheme' => 'http', 'domain' => 'legacy.test', 'path' => '/']);
    $actor = User::factory()->createOne();
    $actor->assignedSiteIds = collect([$site->id]);

    test()->actingAs($actor);

    expect(fn () => RestoreSiteAction::run($site->refresh()))->toThrow(ValidationException::class);
    expect($site->refresh()->trashed())->toBeTrue()->and($domain->fresh()->trashed())->toBeFalse();
});

it('refuses to permanently delete a site while a package holds records that must be kept', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $retainer = new class implements RetainsSiteRecords
    {
        public bool $held = true;

        public function retainedRecords(Site $site): array
        {
            return $this->held ? ['form submissions under legal hold' => 2] : [];
        }
    };
    app()->instance($retainer::class, $retainer);
    app()->tag([$retainer::class], RetainsSiteRecords::TAG);

    expect(fn (): ?bool => $site->forceDelete())
        ->toThrow(SiteHasRetainedRecordsException::class, '2 form submissions under legal hold')
        ->and(Site::withTrashed()->find($site->getKey()))->not->toBeNull();

    $retainer->held = false;
    $site->forceDelete();

    expect(Site::withTrashed()->find($site->getKey()))->toBeNull();
});
