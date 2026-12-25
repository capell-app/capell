<?php

declare(strict_types=1);

use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;

/** A page beneath another one, at /company/about, that also answers at /about-alias. */
function pageBeneathCompany(): Page
{
    $company = Page::factory()->createOne(['name' => 'Company']);
    $language = $company->site->language;
    Translation::factory()->translatable($company)->language($language)->slug('company')->createOne();

    $page = Page::factory()->parent($company)->createOne(['name' => 'About us', 'content_structure_override' => ContentStructure::Html->value]);
    Translation::factory()->translatable($page)->language($language)->slug('about')->createOne(['title' => 'About', 'content' => '<p>Our words</p>']);
    PageUrl::factory()->page($page)->type(UrlTypeEnum::Alias)->createOne(['site_id' => $page->site_id, 'language_id' => $language->getKey(), 'url' => '/about-alias']);

    return $page->refresh();
}

/** @return array<string, mixed> what a version of the page would hold now */
function heldByPage(Page $page): array
{
    return resolve(PageStateSerializer::class)->capture($page->refresh());
}

/** @param  array<string, mixed>  $state */
function recordVersionHolding(Page $page, array $state): int
{
    PageAggregate::retrieve($page->uuid)->recordRevision($state)->persist();

    return resolve(RollbackService::class)->currentVersion($page->uuid);
}

/** @return list<string> */
function notesBeforeRestore(RollbackPreviewData $preview): array
{
    return array_column($preview->issues, 'code');
}

it('keeps what a page has and the version has nothing of when that has no words, and says so first', function (): void {
    $page = pageBeneathCompany();
    $page->terms()->attach(Term::factory()->createOne(), ['position' => 0]);
    PagePropertyValue::factory()->createOne(['site_id' => $page->site_id, 'page_id' => $page->getKey()]);
    $before = heldByPage($page);
    $withoutWords = recordVersionHolding($page, [
        'attributes' => [
            ...$before['attributes'],
            'name' => 'About us, earlier',
            'site_id' => Site::factory()->createOne()->getKey(),
            'parent_id' => null,
            'order' => 9,
            'visible_from' => now()->addYear()->toIso8601String(),
            'visible_until' => now()->addYears(2)->toIso8601String(),
            'content_structure_override' => ContentStructure::Blocks->value,
        ],
        'translations' => [],
        'pageUrls' => [],
        'propertyValues' => [],
        'terms' => [],
    ]);
    $latest = recordVersionHolding($page, $before);

    $preview = BuildRollbackPreviewAction::run($page, $withoutWords);

    expect(notesBeforeRestore($preview))->toBe(['version_without_words'])
        ->and($preview->issues[0]->message)->toBe('No words were saved with this version. The words, web addresses, parent page and publication dates stay as they are now.')
        ->and($preview->isBlocked())->toBeFalse()
        ->and(array_column($preview->fields, 'path'))->toBe(['attributes'])
        ->and(fn (): RollbackPreviewData => ApplyRollbackAction::run($page, $withoutWords))->toThrow(RollbackBlocked::class)
        ->and(heldByPage($page))->toEqual($before);

    ApplyRollbackAction::run($page, $withoutWords, acceptPartial: true);

    $after = [...$before, 'attributes' => [...$before['attributes'], 'name' => 'About us, earlier']];
    $restored = resolve(RollbackService::class)->currentVersion($page->uuid);

    expect(heldByPage($page))->toEqual($after)
        ->and(ResolvePublicPageByUrlAction::run($page->site, $page->site->language, '/company/about')->fields?->title)->toBe('About')
        // The restore itself is a version, and it holds the words that stayed.
        ->and(resolve(RollbackService::class)->targetStateAt($page->uuid, $restored))->toEqual($after);

    ApplyRollbackAction::run($page, $latest);
    expect(heldByPage($page))->toEqual($before);

    ApplyRollbackAction::run($page, $restored);
    expect(heldByPage($page))->toEqual($after);
});

it('takes off what a version has nothing of when it does not say whose it is and no package makes copies of a page', function (): void {
    $page = pageBeneathCompany();
    $version = recordVersionHolding($page, heldByPage($page));
    $page->terms()->attach(Term::factory()->createOne(), ['position' => 0]);

    expect(StoredEvent::query()->where('aggregate_uuid', $page->uuid)->where('aggregate_version', $version)->sole()->meta_data->get('workspace_id'))->toBeNull()
        ->and(PageReviewGuard::handler())->toBeNull();

    ApplyRollbackAction::run($page, $version);

    expect($page->terms()->count())->toBe(0);
});

it('keeps the other addresses of a page when the version has words but no addresses, and says so first', function (): void {
    $page = Page::factory()->createOne();
    $language = $page->site->language;
    // The first version of a page is recorded before its address is made.
    $words = Model::withoutEvents(fn (): Translation => Translation::factory()->translatable($page)->language($language)->slug('about')->createOne(['title' => 'About']));
    $page->load(['translations', 'pageUrls'])->save();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);

    SetupPageUrlsAction::run($page);
    PageUrl::factory()->page($page)->type(UrlTypeEnum::Redirect)->createOne(['site_id' => $page->site_id, 'language_id' => $language->getKey(), 'url' => '/old-site/about.html']);
    $words->refresh()->forceFill(['title' => 'Who we are', 'meta' => [...(array) $words->meta, 'slug' => 'who-we-are']])->save();
    $page->refresh()->load(['translations', 'pageUrls'])->save();

    expect(resolve(RollbackService::class)->targetStateAt($page->uuid, $first)['pageUrls'])->toBe([])
        ->and(notesBeforeRestore(BuildRollbackPreviewAction::run($page, $first)))->toBe(['version_without_addresses']);

    ApplyRollbackAction::run($page, $first);

    expect($page->pageUrls()->whereNull('type')->sole()->url)->toBe('/about')
        ->and($page->pageUrls()->where('type', UrlTypeEnum::Redirect)->pluck('url')->all())->toContain('/old-site/about.html', '/who-we-are')
        ->and(ResolvePublicPageByUrlAction::run($page->site, $language, '/about')->fields?->title)->toBe('About');
});

it('never deletes words or addresses because a state has none', function (): void {
    $page = pageBeneathCompany();
    $before = heldByPage($page);

    resolve(PageStateSerializer::class)->restore($page, [...$before, 'translations' => [], 'pageUrls' => []]);

    expect(heldByPage($page))->toEqual($before);
});
