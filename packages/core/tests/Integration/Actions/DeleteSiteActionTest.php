<?php

declare(strict_types=1);

use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\RestoreSiteAction;
use Capell\Core\Models\DeletionBatch;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\assertSoftDeleted;

it('returns true without recording a new batch when the site is already trashed', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $site->delete();

    expect($site->trashed())->toBeTrue();

    $result = DeleteSiteAction::run($site);

    expect($result)->toBeTrue()
        ->and(DeletionBatch::query()->where('root_type', Site::class)->where('root_id', $site->getKey())->count())->toBe(0);
});

it('records every soft-deleted owned model in a single deletion batch', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $pageUrl = PageUrl::factory()
        ->site($site)
        ->page($page)
        ->state(['language_id' => $site->language_id])
        ->create();
    $siteDomain = $site->siteDomains()->firstOrFail();

    $result = DeleteSiteAction::run($site);

    expect($result)->toBeTrue();

    assertSoftDeleted($site);
    assertSoftDeleted($layout);
    assertSoftDeleted($page);
    assertSoftDeleted($pageUrl);
    assertSoftDeleted($siteDomain);

    $batch = DeletionBatch::query()
        ->where('root_type', Site::class)
        ->where('root_id', $site->getKey())
        ->firstOrFail();

    $recorded = $batch->records()
        ->get()
        ->map(fn ($record): array => [$record->model_type, (int) $record->model_id])
        ->all();

    expect($recorded)
        ->toContain([Site::class, $site->getKey()])
        ->toContain([Layout::class, $layout->getKey()])
        ->toContain([Page::class, $page->getKey()])
        ->toContain([PageUrl::class, $pageUrl->getKey()])
        ->toContain([SiteDomain::class, $siteDomain->getKey()]);
});

/* Bug caught: a rule that kept the site left its pages, addresses and domains deleted. */
it('keeps the pages, addresses and domains of a site that a rule keeps', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    Event::listen('eloquent.deleting: ' . Site::class, static fn (): bool => false);

    expect(DeleteSiteAction::run($site))->toBeFalse()
        ->and($site->fresh()?->trashed())->toBeFalse()
        ->and($page->fresh()?->trashed())->toBeFalse()
        ->and($layout->fresh()?->trashed())->toBeFalse()
        ->and($page->pageUrls()->count())->toBeGreaterThan(0)
        ->and($site->siteDomains()->count())->toBeGreaterThan(0)
        ->and(DeletionBatch::query()->count())->toBe(0);
});

it('takes a site that somebody else has just restored as restored', function (): void {
    $site = Site::factory()->withTranslations()->create();
    DeleteSiteAction::run($site);
    $stale = Site::withTrashed()->findOrFail($site->getKey());
    RestoreSiteAction::run($site);

    expect(RestoreSiteAction::make()->restoreOrSayWhy($stale))->toBeTrue();
});

/* Bug caught: of two rows with one address, a restore brought back the one deleted years ago instead of the one just deleted. */
it('brings back the address that was deleted last', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $own = $page->pageUrls()->whereNull('type')->firstOrFail();
    $row = [
        'site_id' => $site->getKey(), 'language_id' => $own->language_id, 'pageable_type' => $own->pageable_type,
        'pageable_id' => $own->pageable_id, 'url' => '/moved', 'status' => true,
    ];
    DB::table($own->getTable())->insert([...$row, 'type' => null, 'deleted_at' => now()->subDays(3)]);
    $redirectId = DB::table($own->getTable())->insertGetId([...$row, 'type' => 'redirect', 'deleted_at' => null]);

    $page->refresh()->delete();
    Page::withTrashed()->whereKey($page->getKey())->sole()->restore();

    expect(PageUrl::query()->where('url', '/moved')->pluck('id')->map(intval(...))->all())->toBe([$redirectId]);
});

/* Bug caught: a page stayed deleted because of an address that its restore would not have brought back. */
it('restores a page whose last address was off, although another page has that address now', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();
    $other = Page::factory()->site($site)->withTranslations()->create();
    $page->delete();
    $row = static fn (Page $owner, bool $isOn, mixed $deletedAt): array => [
        'site_id' => $site->getKey(), 'language_id' => $site->language_id, 'pageable_type' => $owner->getMorphClass(),
        'pageable_id' => $owner->getKey(), 'url' => '/moved', 'status' => $isOn, 'type' => null, 'deleted_at' => $deletedAt,
    ];
    $table = (new PageUrl)->getTable();
    DB::table($table)->insert($row($page, true, now()->subDay()));
    DB::table($table)->insert($row($page, false, now()));
    DB::table($table)->insert($row($other, true, null));

    expect(Page::withTrashed()->whereKey($page->getKey())->sole()->restore())->toBeTrue();
});
