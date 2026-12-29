<?php

declare(strict_types=1);

use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Model;

it('gives the edit address of a page from a list where lazy loading is forbidden', function (): void {
    Page::factory()->count(2)->create();

    Model::preventLazyLoading();

    try {
        // Laravel guards only models that were read together with others.
        $page = Page::query()->get()->firstOrFail();
        expect($page->preventsLazyLoading)->toBeTrue()
            ->and($page->relationLoaded('blueprint'))->toBeFalse();

        $url = GetEditPageResourceUrlAction::run($page);
    } finally {
        Model::preventLazyLoading(false);
    }

    expect($url)->toBe(rtrim((string) config('app.url'), '/') . '/admin/pages/' . $page->id . '/edit');
});
