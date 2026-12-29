<?php

declare(strict_types=1);

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Listeners\CreateRedirectsForChangedPageUrls;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;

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

/** As the buttons beside the editor do it, which save no version of the page. */
function pressPublishButton(Page $page, PublicationTransition $button): void
{
    app()->instance(AuthorizesPublicationTransition::class, new class implements AuthorizesPublicationTransition
    {
        public function allows(PublicationTransitionRequestData $request): bool
        {
            return true;
        }
    });
    TransitionPublicationAction::run(new PublicationTransitionRequestData($page->refresh(), $button, new User, CarbonImmutable::now()));
    $page->refresh();
}

it('makes one for a page that was published and taken back with the buttons', function (): void {
    $page = pageThatMoves(PublishSentinel::draftValue());
    $this->travel(1)->hours();
    pressPublishButton($page, PublicationTransition::PublishNow);
    $this->travel(30)->days();
    pressPublishButton($page, PublicationTransition::RevertToDraft);

    expect($page->isDraftSentinel())->toBeTrue()
        ->and(moveToNewAddress($page))->toBeTrue();
});

it('makes one for a page that went live on its date and was taken back', function (): void {
    $page = pageThatMoves(now()->addDay());
    $this->travel(2)->days();
    pressPublishButton($page, PublicationTransition::RevertToDraft);

    expect($page->isDraftSentinel())->toBeTrue()
        ->and(moveToNewAddress($page))->toBeTrue();
});

it('makes one for a draft that has a redirect already, or no history to tell from', function (string $case): void {
    $page = pageThatMoves(PublishSentinel::draftValue());

    if ($case === 'redirect') {
        $page->pageUrls()->sole()->replicate()->forceFill(['url' => '/fires', 'type' => UrlTypeEnum::Redirect, 'target_url' => '/stoves'])->saveQuietly();
    } else {
        StoredEvent::query()->where('aggregate_uuid', $page->aggregateUuid())->toBase()->delete();
    }

    expect(moveToNewAddress($page))->toBeTrue();
})->with(['redirect', 'no history']);

it('reads the history of a page once, however many languages it has', function (): void {
    $parent = pageThatMoves(PublishSentinel::draftValue());
    $languages = [$parent->site->language, Language::factory()->french()->createOne()];
    $changes = static fn (string $name): array => collect($languages)
        ->mapWithKeys(static fn (Language $language): array => [$language->id => ['old' => '/' . $name, 'new' => '/new/' . $name]])->all();
    $children = [];

    foreach (['one', 'two', 'three'] as $name) {
        $child = Page::factory()->site($parent->site)->parent($parent)->withTranslations($languages[0], [], slug: $name)->createOne(['visible_from' => PublishSentinel::draftValue()]);
        PageSavedAction::run($child);
        $children[$child->id] = $changes($name);
    }

    DB::enableQueryLog();
    resolve(CreateRedirectsForChangedPageUrls::class)->handleUrlRewrite(new PageUrlsRewritten($parent, $changes('stoves'), $children));
    $reads = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains((string) $query['query'], 'stored_events'));

    // Four pages move, each in two languages.
    expect($reads->count())->toBeLessThanOrEqual(4)
        ->and(PageUrl::query()->where('type', UrlTypeEnum::Redirect)->exists())->toBeFalse();
});
