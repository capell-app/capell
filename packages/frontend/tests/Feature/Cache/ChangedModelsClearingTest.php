<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\ChangedModelsClearing;
use Illuminate\Support\Sleep;

it('never waits for a lock it holds itself', function (): void {
    $page = Page::factory()->createOne();
    $translation = Translation::factory()->translatable($page)->createOne(['language_id' => $page->site->language_id]);
    Sleep::fake();

    resolve(ChangedModelsClearing::class)->clear([$page, $translation, $page->site], resolve(CacheInvalidationRegistry::class));

    Sleep::assertNeverSlept();
});
