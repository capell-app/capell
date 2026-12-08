<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordNotFoundActivityAction;
use Capell\Core\Actions\Redirects\CreateSuggestedRedirectsAction;
use Capell\Core\Actions\Redirects\DismissRedirectSuggestionAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Actions\Redirects\SuggestRedirectTargetAction;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectSuggestionDismissal;
use Capell\Core\Models\Site;

/** @return array{Site, Language} */
function suggestedRedirectsSite(): array
{
    $english = Language::query()->where('code', 'en')->first() ?? Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english])->createOne();

    return [$site, $english];
}

/** A published page served at the given address. */
function suggestedRedirectsPage(Site $site, Language $language, string $url, bool $published = true): Page
{
    $factory = Page::factory()->site($site);
    $page = ($published ? $factory->published() : $factory->pending())->createOne(['visible_until' => null]);
    PageUrl::factory()->site($site)->language($language)->page($page)->createOne(['url' => $url]);

    return $page;
}

it('recommends the page that used to own a missing address', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    $page = suggestedRedirectsPage($site, $english, '/plans-and-pricing');
    // The page's former address, removed when its slug changed and the redirect was deleted.
    PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => '/old-pricing'])->delete();

    $suggestion = resolve(SuggestRedirectTargetAction::class)->execute($site, $english, '/old-pricing');

    expect($suggestion?->targetUrl)->toBe('/plans-and-pricing')
        ->and($suggestion?->confidence)->toBe(95)
        ->and($suggestion?->reason)->toContain('/plans-and-pricing');
});

it('matches an address that differs only in case, extension or trailing slash', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/about-us');

    $suggestion = resolve(SuggestRedirectTargetAction::class)->execute($site, $english, '/About-Us.html/?ref=mail');

    expect($suggestion?->targetUrl)->toBe('/about-us')
        ->and($suggestion?->confidence)->toBe(90);
});

it('matches a page that moved under another parent by its slug, then by wording', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/news/annual-report-2025');
    suggestedRedirectsPage($site, $english, '/contact');

    $matcher = resolve(SuggestRedirectTargetAction::class);

    expect($matcher->execute($site, $english, '/blog/annual-report-2025')?->targetUrl)->toBe('/news/annual-report-2025')
        ->and($matcher->execute($site, $english, '/blog/annual-report-2024')?->targetUrl)->toBe('/news/annual-report-2025')
        ->and($matcher->execute($site, $english, '/blog/annual-report-2024')?->confidence)->toBeLessThanOrEqual(65)
        ->and($matcher->execute($site, $english, '/zzz-qqq'))->toBeNull();
});

it('never recommends an unpublished page or a page on another site', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    [$otherSite] = suggestedRedirectsSite();
    suggestedRedirectsPage($site, $english, '/pricing', published: false);
    suggestedRedirectsPage($otherSite, $english, '/pricing');

    expect(resolve(SuggestRedirectTargetAction::class)->execute($site, $english, '/Pricing'))->toBeNull();
});

it('lists missing addresses visitors still reach, busiest first, without answered or dismissed ones', function (): void {
    [$site, $english] = suggestedRedirectsSite();
    $page = suggestedRedirectsPage($site, $english, '/plans-and-pricing');
    $record = resolve(RecordNotFoundActivityAction::class);

    foreach (['/old-pricing' => 3, '/old-team' => 1, '/old-jobs' => 2, '/old-blog' => 1] as $url => $hits) {
        PageUrl::factory()->site($site)->language($english)->page($page)->createOne(['url' => $url])->delete();

        for ($i = 0; $i < $hits; $i++) {
            $record->execute($site, 'en', $url);
        }
    }

    // A visitor-typed path is never kept, and an address with an entry again is answered.
    $record->execute($site, 'en', '/never-published');
    PageUrl::factory()->site($site)->language($english)->manualRedirect()->createOne(['url' => '/old-team', 'target_url' => '/plans-and-pricing']);
    resolve(DismissRedirectSuggestionAction::class)->execute((int) $site->getKey(), (int) $english->getKey(), '/old-blog', null);

    $suggestions = resolve(ListRedirectSuggestionsAction::class)->execute([(int) $site->getKey()]);

    expect(array_map(static fn (RedirectSuggestionData $suggestion): array => [$suggestion->url, $suggestion->hits], $suggestions))
        ->toBe([['/old-pricing', 3], ['/old-jobs', 2]])
        ->and($suggestions[0]->suggestion?->targetUrl)->toBe('/plans-and-pricing')
        ->and($suggestions[0]->lastSeenOn)->toBe(now('UTC')->toDateString())
        ->and(RedirectSuggestionDismissal::query()->where('url', '/old-blog')->exists())->toBeTrue();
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
        // Each of these would loop with the one before or with an existing redirect.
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
