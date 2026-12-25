<?php

declare(strict_types=1);

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;

function pageThatMoves(mixed $visibleFrom): Page
{
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations([$language])->createOne();
    $page = Page::factory()->site($site)->withTranslations($language, ['title' => 'Stoves'], slug: 'stoves')
        ->createOne(['visible_from' => $visibleFrom, 'visible_until' => null, 'meta' => null]);
    PageSavedAction::run($page);

    return $page;
}

function moveToNewAddress(Page $page): bool
{
    $translation = $page->translations()->firstOrFail();
    $translation->update(['meta' => [...($translation->meta ?? []), 'slug' => 'wood-stoves']]);

    expect($page->pageUrls()->whereNull('type')->value('url'))->toBe('/wood-stoves');

    return PageUrl::query()->where('url', '/stoves')->where('type', UrlTypeEnum::Redirect)->exists();
}

it('makes no redirect for a page that was never live', function (string $state): void {
    $visibleFrom = $state === 'draft' ? PublishSentinel::draftValue() : now()->addWeek();

    expect(moveToNewAddress(pageThatMoves($visibleFrom)))->toBeFalse();
})->with(['draft', 'waits for its date']);

it('makes one for a page that is live or has been', function (): void {
    expect(moveToNewAddress(pageThatMoves(now()->subDay())))->toBeTrue();
});

it('makes one for a page that has come to its end', function (): void {
    $page = pageThatMoves(now()->subDay());
    $page->update(['visible_until' => now()->subHour()]);

    expect(moveToNewAddress($page))->toBeTrue();
});

it('makes one for a page that was live and was taken back to a draft', function (): void {
    $page = pageThatMoves(now()->subDay());
    $page->update(['visible_from' => PublishSentinel::draftValue()]);

    expect(moveToNewAddress($page))->toBeTrue();
});
