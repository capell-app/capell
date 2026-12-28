<?php

declare(strict_types=1);

use Capell\Core\Actions\PageDeletedAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Lookup\ArrayCache;
use Illuminate\Support\Facades\Event;

it('forgets what was remembered about the relations of a page once it is deleted', function (): void {
    $page = Page::factory()->createOne();
    $key = CacheEnum::relationExistsKey($page, 'translations');
    $cache = resolve(ArrayCache::class);
    $cache->remember($key, static fn (): bool => true, asBool: true);

    PageDeletedAction::run($page);

    expect($cache->remember($key, static fn (): bool => false, asBool: true))->toBeFalse();
});

it('dispatches PageDeleted with form data', function (): void {
    Event::fake([PageDeleted::class]);

    $site = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);

    PageDeletedAction::run($page, ['custom_key' => 'value']);

    Event::assertDispatched(
        PageDeleted::class,
        fn (PageDeleted $event): bool => $event->page->is($page) && $event->formData === ['custom_key' => 'value'],
    );
});

it('announces an admin deletion once, carrying the form data, so a chosen redirect is not overwritten', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $events = [];

    Event::listen(PageDeleted::class, function (PageDeleted $event) use (&$events): void {
        $events[] = $event->formData;
    });

    PageDeletedAction::run($page, ['redirect_to' => '/docs']);

    expect($events)->toBe([['redirect_to' => '/docs']])
        ->and(Page::onlyTrashed()->whereKey($page->id)->exists())->toBeTrue();
});
