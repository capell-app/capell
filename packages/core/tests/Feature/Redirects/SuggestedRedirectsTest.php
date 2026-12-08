<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Actions\Redirects\CreateSuggestedRedirectsAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Actions\Redirects\SuggestRedirectTargetAction;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;

/** @return array{Site, Language} */
function suggestedRedirectsSite(): array
{
    $english = Language::query()->where('code', 'en')->first() ?? Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english])->createOne();

    return [$site, $english];
}

function suggestedRedirectsPage(Site $site, Language $language, string $url, bool $published = true): Page
{
    $factory = Page::factory()->site($site);
    $page = ($published ? $factory->published() : $factory->pending())->createOne(['visible_until' => null]);
    PageUrl::factory()->site($site)->language($language)->page($page)->createOne(['url' => $url]);

    return $page;
}

it('suggests a published page with the same slug, then the nearest published parent', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/news/annual-report');
    suggestedRedirectsPage($site, $english, '/blog');
    suggestedRedirectsPage($site, $english, '/');

    $matcher = resolve(SuggestRedirectTargetAction::class);

    expect($matcher->execute($site, $english, '/blog/Annual-Report'))->toBe('/news/annual-report')
        ->and($matcher->execute($site, $english, '/blog/2024/old-post'))->toBe('/blog')
        // The home page is never suggested.
        ->and($matcher->execute($site, $english, '/team/old-member'))->toBeNull();
});

it('never suggests an unpublished page or a page on another site', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    [$otherSite] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/pricing', published: false);
    suggestedRedirectsPage($otherSite, $english, '/pricing');

    expect(resolve(SuggestRedirectTargetAction::class)->execute($site, $english, '/old/pricing'))->toBeNull();
});

it('lists missing addresses visitors still reach, busiest first, without answered ones', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    $page = suggestedRedirectsPage($site, $english, '/plans/pricing');
    $record = resolve(RecordNotFoundActivityAction::class);

    foreach (['/old/pricing' => 1, '/old-jobs' => 2, '/old-team' => 3] as $url => $hits) {
        PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $url])->delete();

        for ($i = 0; $i < $hits; $i++) {
            $record->execute($site, 'en', $url);
        }
    }

    // A path the site never published is not kept, and an address with an entry again is answered.
    $record->execute($site, 'en', '/never-published');
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/old-team', 'target_url' => '/plans/pricing']);

    $suggestions = resolve(ListRedirectSuggestionsAction::class)->execute([(int) $site->getKey()]);

    expect(array_map(static fn (RedirectSuggestionData $suggestion): array => [$suggestion->url, $suggestion->hits, $suggestion->targetUrl], $suggestions))
        ->toBe([['/old-jobs', 2, null], ['/old/pricing', 1, '/plans/pricing']]);
});

it('fills the list past answered addresses, so fixing the busiest shows the next ones', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    $page = suggestedRedirectsPage($site, $english, '/kept');
    $record = resolve(RecordNotFoundActivityAction::class);
    $limit = ListRedirectSuggestionsAction::LIMIT;

    foreach (range(1, $limit + 5) as $number) {
        $url = sprintf('/gone-%02d', $number);
        PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $url])->delete();
        $record->execute($site, 'en', $url);
    }

    // The five that rank first are answered, so the five after the limit take their places.
    foreach (range(1, 5) as $number) {
        PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => sprintf('/gone-%02d', $number), 'target_url' => '/kept']);
    }

    $urls = array_map(
        static fn (RedirectSuggestionData $suggestion): string => $suggestion->url,
        resolve(ListRedirectSuggestionsAction::class)->execute([(int) $site->getKey()]),
    );

    expect($urls)->toHaveCount($limit)
        ->and($urls[0])->toBe('/gone-06')
        ->and($urls[$limit - 1])->toBe(sprintf('/gone-%02d', $limit + 5));
});

it('creates permanent manual redirects and skips any that would loop, chain or clash', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/plans-and-pricing');
    $siteId = (int) $site->getKey();
    $languageId = (int) $english->getKey();
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/moved', 'target_url' => '/old-a']);
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/hop', 'target_url' => '/plans-and-pricing']);

    $result = resolve(CreateSuggestedRedirectsAction::class)->execute([
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/old-pricing', 'target_url' => '/plans-and-pricing'],
        // The second loops back through the first.
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/old-x', 'target_url' => '/old-y'],
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/old-y', 'target_url' => '/old-x'],
        // Its destination is itself a redirect.
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/old-b', 'target_url' => '/hop'],
        // An existing redirect already sends visitors to it.
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/old-a', 'target_url' => '/plans-and-pricing'],
        // It already has an entry.
        ['site_id' => $siteId, 'language_id' => $languageId, 'url' => '/plans-and-pricing', 'target_url' => '/old-pricing'],
    ]);

    expect($result->created)->toBe(['/old-pricing', '/old-x'])
        ->and(array_column($result->skipped, 'url'))->toBe(['/old-y', '/old-b', '/old-a', '/plans-and-pricing']);

    $created = PageUrl::query()->where('site_id', $siteId)->where('url', '/old-pricing')->sole();

    expect($created->type)->toBe(UrlTypeEnum::Redirect)
        ->and($created->status_code)->toBe(RedirectStatusCodeEnum::Permanent)
        ->and($created->is_manual)->toBeTrue()
        ->and($created->status)->toBeTrue()
        ->and($created->target_url)->toBe('/plans-and-pricing')
        ->and(PageUrl::query()->where('site_id', $siteId)->whereIn('url', ['/old-y', '/old-b', '/old-a'])->exists())->toBeFalse();
});
